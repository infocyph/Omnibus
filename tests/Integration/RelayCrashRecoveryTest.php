<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Integration;

use DateTimeImmutable;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerTransport;
use Infocyph\Omnibus\Integration\DBLayer\QueueSchema;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use RuntimeException;
use Throwable;

/**
 * @param callable():never $operation
 * @throws RuntimeException
 */
function omnibusRelayCrashProbe(callable $operation): void
{
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to fork relay crash probe.');
    }
    if ($pid === 0) {
        try {
            $operation();
        } catch (Throwable $failure) {
            fwrite(STDERR, $failure->getMessage() . PHP_EOL);
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM]);
            omnibusRelayKillChild(SIGTERM);
        }
    }

    $status = 0;
    $reaped = pcntl_waitpid($pid, $status);
    $status = IntegrationEnvironment::waitStatus($status);
    expect($reaped)->toBe($pid)
        ->and(pcntl_wifsignaled($status))->toBeTrue()
        ->and(pcntl_wtermsig($status))->toBe(SIGKILL);
}

/** @throws RuntimeException */
function omnibusRelayKillChild(int $signal = SIGKILL): never
{
    $self = IntegrationEnvironment::processId();
    if (!posix_kill($self, $signal)) {
        throw new RuntimeException('Unable to terminate relay crash probe.');
    }

    while (true) {
        usleep(10_000);
    }
}

test('atomic relay survives process loss and repeated delivery has one durable effect', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'omnibus-relay-recovery-');
    if ($database === false) {
        throw new RuntimeException('Unable to allocate relay recovery database.');
    }

    $config = ['driver' => 'sqlite', 'database' => $database];
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $messageId = 'relay-crash-recovery';

    try {
        $connection = new Connection(ConnectionConfig::fromArray($config));
        foreach (QueueSchema::statements('sqlite') as $statement) {
            $connection->statement($statement);
        }
        $connection->statement('CREATE TABLE relay_outbox (id VARCHAR(191) PRIMARY KEY, sent INTEGER NOT NULL)');
        $connection->statement('CREATE TABLE relay_effects (id VARCHAR(191) PRIMARY KEY)');
        $connection->insert('INSERT INTO relay_outbox (id, sent) VALUES (?, ?)', [$messageId, 0]);
        $connection->disconnect();
        unset($connection);

        foreach ([false, true] as $commit) {
            omnibusRelayCrashProbe(static function () use ($config, $clock, $messageId, $commit): never {
                $connection = new Connection(ConnectionConfig::fromArray($config));
                $transport = new DBLayerTransport($connection, TestSerializer::make(), $clock);
                $connection->begin();
                $pending = $connection->scalar('SELECT sent FROM relay_outbox WHERE id = ?', [$messageId]);
                if (!in_array($pending, [0, '0'], true)) {
                    throw new RuntimeException('Relay has no pending outbox record.');
                }
                $transport->send(
                    new Envelope(new TestCommand('relay effect'), [new MessageIdStamp($messageId)]),
                    'relay',
                );
                $connection->update('UPDATE relay_outbox SET sent = 1 WHERE id = ?', [$messageId]);
                if ($commit) {
                    $connection->commit();
                }
                omnibusRelayKillChild();
            });

            $connection = new Connection(ConnectionConfig::fromArray($config));
            $transport = new DBLayerTransport($connection, TestSerializer::make(), $clock);
            expect(in_array(
                $connection->scalar('SELECT sent FROM relay_outbox WHERE id = ?', [$messageId]),
                $commit ? [1, '1'] : [0, '0'],
                true,
            ))->toBeTrue()
                ->and($transport->size('relay'))->toBe($commit ? 1 : 0);
            $connection->disconnect();
            unset($transport, $connection);
        }

        // Commit the effect but lose the process before acknowledging delivery.
        omnibusRelayCrashProbe(static function () use ($config, $clock, $messageId): never {
            $connection = new Connection(ConnectionConfig::fromArray($config));
            $transport = new DBLayerTransport($connection, TestSerializer::make(), $clock);
            $reservations = [...$transport->receive('relay', visibilitySeconds: 1.0)];
            if (count($reservations) !== 1 || $reservations[0]->messageId !== $messageId) {
                throw new RuntimeException('Missing initial durable relay delivery.');
            }
            $connection->insert('INSERT INTO relay_effects (id) VALUES (?)', [$messageId]);
            omnibusRelayKillChild();
        });

        $clock->advance('+2 seconds');
        $connection = new Connection(ConnectionConfig::fromArray($config));
        $transport = new DBLayerTransport($connection, TestSerializer::make(), $clock);
        $reservations = [...$transport->receive('relay', visibilitySeconds: 1.0)];
        expect($reservations)->toHaveCount(1);
        $reservation = $reservations[0];
        expect($reservation->messageId)->toBe($messageId)
            ->and($reservation->attempt)->toBe(2)
            ->and($reservation->envelope()->message)->toEqual(new TestCommand('relay effect'));

        // Application-owned primary-key idempotency, not exactly-once transport delivery.
        $connection->transaction(static function () use ($connection, $transport, $reservation, $messageId): void {
            $connection->statement('INSERT OR IGNORE INTO relay_effects (id) VALUES (?)', [$messageId]);
            $transport->acknowledge($reservation);
        });

        expect($transport->size('relay'))->toBe(0)
            ->and($connection->scalar('SELECT COUNT(*) FROM relay_effects'))->toBeIn([1, '1'])
            ->and($connection->scalar('SELECT sent FROM relay_outbox WHERE id = ?', [$messageId]))->toBeIn([1, '1']);
        $connection->disconnect();
    } finally {
        foreach ([$database, $database . '-journal', $database . '-wal', $database . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});
