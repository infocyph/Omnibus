<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Integration;

use DateTimeImmutable;
use DomainException;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Exceptions\TransactionException;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\DirectExecutionScope;
use Infocyph\Omnibus\Envelope\ChainStamp;
use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureRetryClaimUnavailable;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerFailureStore;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerTransport;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerWorkflowStore;
use Infocyph\Omnibus\Integration\DBLayer\QueueSchema;
use Infocyph\Omnibus\Integration\CacheLayer\UniqueTransport;
use Infocyph\Omnibus\Serialization\CallbackEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\CallbackMessageCodec;
use Infocyph\Omnibus\Serialization\CoreStampCodecs;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\MessageCodecRegistry;
use Infocyph\Omnibus\Serialization\StampCodecRegistry;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Tests\Fixtures\BinaryEnvelopeSerializer;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\InMemoryLockProvider;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use Infocyph\Omnibus\Telemetry\ObservedTransport;
use Infocyph\Omnibus\Telemetry\TelemetrySink;
use Infocyph\Omnibus\Transport\InvalidReservation;
use Infocyph\Omnibus\Workflow\WorkflowCoordinator;
use Infocyph\Omnibus\Workflow\WorkflowExecutionScope;
use Infocyph\Omnibus\Workflow\WorkflowFailureStore;
use Infocyph\Omnibus\Workflow\WorkflowInconsistentDelivery;
use Infocyph\Omnibus\Workflow\WorkflowItemStatus;
use Infocyph\Omnibus\Workflow\WorkflowNotFound;
use Infocyph\Omnibus\Workflow\WorkflowStatus;
use Infocyph\Omnibus\Workflow\WorkflowTransport;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * @return array{Connection, DBLayerTransport, DBLayerFailureStore, FrozenClock, JsonEnvelopeSerializer}
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \InvalidArgumentException
 * @throws \Throwable
 */
function omnibusDatabaseQueue(?int $maxParams = null, ?int $maxParamBytes = null): array
{
    $configuration = [
        'driver' => 'sqlite',
        'database' => ':memory:',
    ];
    $security = [];
    if ($maxParams !== null) {
        $security['max_params'] = $maxParams;
    }
    if ($maxParamBytes !== null) {
        $security['max_param_bytes'] = $maxParamBytes;
    }
    if ($security !== []) {
        $configuration['security'] = $security;
    }
    $connection = new Connection(ConnectionConfig::fromArray($configuration));
    foreach (QueueSchema::statements('sqlite') as $statement) {
        $connection->statement($statement);
    }
    $serializer = new JsonEnvelopeSerializer(
        new MessageCodecRegistry([
            new CallbackMessageCodec(
                'test.command.v1',
                TestCommand::class,
                static fn(TestCommand $message): array => ['value' => $message->value],
                static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
            ),
        ]),
        new StampCodecRegistry(CoreStampCodecs::all()),
    );
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00.123456+00:00'));

    return [
        $connection,
        new DBLayerTransport($connection, $serializer, $clock),
        new DBLayerFailureStore($connection, $serializer, clock: $clock),
        $clock,
        $serializer,
    ];
}

/**
 * Run an operation while another process holds SQLite's write lock.
 *
 * @template T
 * @param array<string, mixed> $configuration
 * @param callable():T $operation
 * @return T
 * @throws \RuntimeException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \InvalidArgumentException
 * @throws \Throwable
 */
function omnibusWithSqliteWriteLock(array $configuration, callable $operation, int $holdMicroseconds): mixed
{
    $ready = sys_get_temp_dir() . '/omnibus-sqlite-lock-' . bin2hex(random_bytes(8));
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to fork the SQLite lock holder.');
    }
    if ($pid === 0) {
        $blocker = new Connection(ConnectionConfig::fromArray($configuration));
        try {
            $blocker->begin();
            $blocker->update(
                'UPDATE omnibus_messages SET created_at = created_at WHERE id = (SELECT id FROM omnibus_messages LIMIT 1)',
            );
            file_put_contents($ready, 'ready');
            usleep($holdMicroseconds);
            $blocker->rollBack();
            omnibusTerminateSqliteLockHolder(15);
        } catch (Throwable) {
            omnibusTerminateSqliteLockHolder(9);
        }
    }

    try {
        for ($attempt = 0; $attempt < 500 && !is_file($ready); $attempt++) {
            clearstatcache(true, $ready);
            usleep(2_000);
        }
        if (!is_file($ready)) {
            throw new RuntimeException('SQLite lock holder did not become ready.');
        }

        return $operation();
    } finally {
        $status = 0;
        $reaped = pcntl_waitpid($pid, $status);
        $status = \Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment::waitStatus($status);
        if (is_file($ready)) {
            unlink($ready);
        }
        if ($reaped !== $pid || !pcntl_wifsignaled($status) || pcntl_wtermsig($status) !== SIGTERM) {
            throw new RuntimeException('SQLite lock holder failed.');
        }
    }
}

/**
 * @return array{total:int,committed:int,rolled_back:int,deadlocks:int}
 * @throws \RuntimeException
 */
function omnibusTransactionCounts(Connection $connection): array
{
    $stats = $connection->transactionStats();
    if ($stats === []) {
        throw new RuntimeException('Expected transaction statistics after a database operation.');
    }

    return [
        'total' => omnibusTransactionCounter($stats, 'total'),
        'committed' => omnibusTransactionCounter($stats, 'committed'),
        'rolled_back' => omnibusTransactionCounter($stats, 'rolled_back'),
        'deadlocks' => omnibusTransactionCounter($stats, 'deadlocks'),
    ];
}

/**
 * @param array<string, mixed> $stats
 * @throws RuntimeException
 */
function omnibusTransactionCounter(array $stats, string $key): int
{
    $value = $stats[$key] ?? null;
    if (!is_int($value)) {
        throw new RuntimeException('Missing or invalid transaction statistic: ' . $key);
    }

    return $value;
}

/**
 * @throws \RuntimeException
 */
function omnibusTerminateSqliteLockHolder(int $signal): never
{
    pcntl_sigprocmask(SIG_UNBLOCK, [$signal]);
    $pid = getmypid();
    if (!is_int($pid) || !posix_kill($pid, $signal)) {
        throw new RuntimeException('Unable to terminate the SQLite lock holder.');
    }

    while (true) {
        usleep(10_000);
    }
}

test('DBLayer transport sends, batch reserves, releases, and conditionally acknowledges', function (): void {
    [, $transport, , $clock] = omnibusDatabaseQueue();
    $sent = $transport->send(new Envelope(new TestCommand('first')), 'work');
    $transport->send(
        new Envelope(new TestCommand('delayed'), [new DelayStamp(2)]),
        'work',
    );

    $messageId = $sent->last(MessageIdStamp::class);
    $reservations = [...$transport->receive('work', 10, 5)];

    expect($messageId)->toBeInstanceOf(MessageIdStamp::class)
        ->and($reservations)->toHaveCount(1)
        ->and($reservations[0]->attempt)->toBe(1)
        ->and($transport->size('work'))->toBe(0);

    $transport->release($reservations[0], 1);
    expect($transport->size('work'))->toBe(0);

    $clock->advance('+1 second');
    $redelivered = [...$transport->receive('work')][0];
    expect($redelivered->attempt)->toBe(2);
    $transport->acknowledge($redelivered);

    $clock->advance('+1 second');
    expect($transport->size('work'))->toBe(1);
});

test('DBLayer caps queue reservations and workflow claims to the effective bind budget', function (): void {
    [$connection, $transport, , , $serializer] = omnibusDatabaseQueue(16);
    $messages = [];
    for ($index = 0; $index < 20; $index++) {
        $messages[] = new Envelope(new TestCommand('bounded-' . $index));
        $transport->send($messages[$index], 'bounded');
    }

    $reservations = [...$transport->receive('bounded', 1_000)];
    $receiveLimit = $connection->safeBatchSize(
        parametersPerRow: 1,
        fixedBindings: 2,
        requested: 1_000,
    );

    $store = new DBLayerWorkflowStore($connection, $serializer);
    $workflowId = '01LOWBINDLIMIT000000000000';
    $store->createBatch($workflowId, $messages, 'bounded-workflow');
    $claims = $store->claimPending($workflowId, 1_000);
    $claimLimit = $connection->safeBatchSize(
        parametersPerRow: 1,
        fixedBindings: 3,
        requested: 1_000,
    );

    expect($reservations)->toHaveCount($receiveLimit)
        ->and(count($reservations) + 2)->toBeLessThanOrEqual($connection->effectiveMaxBindParameters())
        ->and($claims)->toHaveCount($claimLimit)
        ->and(count($claims) + 3)->toBeLessThanOrEqual($connection->effectiveMaxBindParameters());
});

test('DBLayer durable adapters round trip arbitrary serializer bytes on SQLite', function (): void {
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    foreach (QueueSchema::statements('sqlite') as $statement) {
        $connection->statement($statement);
    }

    $serializer = BinaryEnvelopeSerializer::make();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new DBLayerTransport($connection, $serializer, $clock);
    $transport->send(new Envelope(new TestCommand('binary')), 'work');
    $reservation = [...$transport->receive('work')][0];

    $failures = new DBLayerFailureStore($connection, $serializer, clock: $clock);
    $raw = "\x00\xFFraw\x80";
    $failures->add(FailedMessage::undecodable(
        'binary-raw',
        'work',
        $raw,
        1,
        $clock->now(),
        JsonException::class,
        'binary',
    ));

    $workflows = new DBLayerWorkflowStore($connection, $serializer, clock: $clock);
    $workflowId = '01BINARYPAYLOAD00000000000';
    $workflows->createBatch($workflowId, [new Envelope(new TestCommand('workflow-binary'))], 'work');
    $claim = $workflows->claimPending($workflowId)[0];

    expect($reservation->envelope()->message)->toEqual(new TestCommand('binary'))
        ->and($failures->find('binary-raw')?->payload)->toBe($raw)
        ->and($claim->item->envelope->message)->toEqual(new TestCommand('workflow-binary'));
});

test('DBLayer transport exposes poison payloads as terminal reservations', function (): void {
    [$connection, $transport] = omnibusDatabaseQueue();
    $connection->insert(
        'INSERT INTO omnibus_messages (id, message_id, queue_name, payload, available_at, attempts, reserved_until, receipt, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, ?)',
        ['01POISON000000000000000000', 'poison-message', 'work', '{broken', 0, 0],
    );

    $reservation = [...$transport->receive('work')][0];

    expect($reservation->decodingFailure()?->payload)->toBe('{broken');
    $transport->reject($reservation);
    expect($transport->size('work'))->toBe(0);
});

test('DBLayer transport reclaims expired reservations and rejects stale receipts', function (): void {
    [, $transport, , $clock] = omnibusDatabaseQueue();
    $transport->send(new Envelope(new TestCommand('crash')), 'work');
    $stale = [...$transport->receive('work', visibilitySeconds: 1)][0];

    $clock->advance('+2 seconds');
    $current = [...$transport->receive('work')][0];

    expect($current->attempt)->toBe(2)
        ->and(fn() => $transport->acknowledge($stale))
        ->toThrow(InvalidReservation::class);
    $transport->acknowledge($current);
});

test('DBLayer alone bounds transaction retries and can succeed on a later attempt', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'omnibus-retry-success-');
    if ($database === false) {
        throw new RuntimeException('Unable to allocate a temporary SQLite database.');
    }
    $configuration = [
        'driver' => 'sqlite',
        'database' => $database,
        'options' => [PDO::ATTR_TIMEOUT => 0],
    ];
    $serializer = TestSerializer::make();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));

    try {
        $seed = new Connection(ConnectionConfig::fromArray($configuration));
        foreach (QueueSchema::statements('sqlite') as $statement) {
            $seed->statement($statement);
        }
        (new DBLayerTransport($seed, $serializer, $clock))
            ->send(new Envelope(new TestCommand('retry-success')), 'work');
        $seed->disconnect();

        $stats = omnibusWithSqliteWriteLock(
            $configuration,
            function () use ($configuration, $serializer, $clock): array {
                $connection = new Connection(ConnectionConfig::fromArray($configuration));
                $transport = new DBLayerTransport($connection, $serializer, $clock);
                $reservations = [...$transport->receive('work')];

                expect($reservations)->toHaveCount(1);

                $stats = omnibusTransactionCounts($connection);
                expect($connection->resetRuntimeStateForReuse())->toBeTrue();
                $connection->disconnect();

                return $stats;
            },
            180_000,
        );

        expect($stats['total'])->toBeGreaterThan(1)
            ->and($stats['total'])->toBeLessThanOrEqual(3)
            ->and($stats['committed'])->toBe(1);
    } finally {
        if (is_file($database)) {
            unlink($database);
        }
    }
});

test('DBLayer alone exhausts transaction retries without Omnibus amplification', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'omnibus-retry-exhausted-');
    if ($database === false) {
        throw new RuntimeException('Unable to allocate a temporary SQLite database.');
    }
    $configuration = [
        'driver' => 'sqlite',
        'database' => $database,
        'options' => [PDO::ATTR_TIMEOUT => 0],
    ];
    $serializer = TestSerializer::make();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));

    try {
        $seed = new Connection(ConnectionConfig::fromArray($configuration));
        foreach (QueueSchema::statements('sqlite') as $statement) {
            $seed->statement($statement);
        }
        (new DBLayerTransport($seed, $serializer, $clock))
            ->send(new Envelope(new TestCommand('retry-exhausted')), 'work');
        $seed->disconnect();

        $stats = omnibusWithSqliteWriteLock(
            $configuration,
            function () use ($configuration, $serializer, $clock): array {
                $connection = new Connection(ConnectionConfig::fromArray($configuration));
                $transport = new DBLayerTransport($connection, $serializer, $clock);

                expect(fn() => [...$transport->receive('work')])->toThrow(TransactionException::class);

                $stats = omnibusTransactionCounts($connection);
                expect($connection->resetRuntimeStateForReuse())->toBeTrue();
                $connection->disconnect();

                return $stats;
            },
            450_000,
        );

        expect($stats['total'])->toBe(3)
            ->and($stats['committed'])->toBe(0)
            ->and($stats['rolled_back'])->toBe(3)
            ->and($stats['deadlocks'])->toBe(2);
    } finally {
        if (is_file($database)) {
            unlink($database);
        }
    }
});

test('receipt-guarded query retries settle a reservation only once', function (string $operation): void {
    $database = tempnam(sys_get_temp_dir(), 'omnibus-query-retry-');
    if ($database === false) {
        throw new RuntimeException('Unable to allocate a temporary SQLite database.');
    }
    $configuration = [
        'driver' => 'sqlite',
        'database' => $database,
        'options' => [PDO::ATTR_TIMEOUT => 0],
    ];
    $serializer = TestSerializer::make();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));

    try {
        $seed = new Connection(ConnectionConfig::fromArray($configuration));
        foreach (QueueSchema::statements('sqlite') as $statement) {
            $seed->statement($statement);
        }
        $seedTransport = new DBLayerTransport($seed, $serializer, $clock);
        $seedTransport->send(new Envelope(new TestCommand($operation)), 'work');
        $reservation = [...$seedTransport->receive('work')][0];
        $seed->disconnect();

        omnibusWithSqliteWriteLock(
            $configuration,
            function () use ($configuration, $serializer, $clock, $reservation, $operation): void {
                $connection = new Connection(ConnectionConfig::fromArray($configuration));
                $transport = new DBLayerTransport($connection, $serializer, $clock);
                if ($operation === 'acknowledge') {
                    $transport->acknowledge($reservation);
                } else {
                    $transport->release($reservation);
                }

                expect(fn() => $operation === 'acknowledge'
                    ? $transport->acknowledge($reservation)
                    : $transport->release($reservation))
                    ->toThrow(InvalidReservation::class)
                    ->and($transport->size('work'))->toBe($operation === 'acknowledge' ? 0 : 1);
                expect($connection->resetRuntimeStateForReuse())->toBeTrue();
                $connection->disconnect();
            },
            180_000,
        );
    } finally {
        if (is_file($database)) {
            unlink($database);
        }
    }
})->with(['acknowledge', 'release']);

test('DBLayer failure store round trips decoded and raw failures and prunes by time', function (): void {
    [, , $failures, $clock] = omnibusDatabaseQueue();
    $failures->add(FailedMessage::decoded(
        'decoded-1',
        'work',
        new Envelope(new TestCommand('failed')),
        2,
        $clock->now(),
        RuntimeException::class,
        'failed',
    ));
    $failures->add(FailedMessage::undecodable(
        'raw-1',
        'work',
        '{broken',
        1,
        $clock->now()->modify('+1 second'),
        JsonException::class,
        'Syntax error',
    ));

    expect($failures->all())->toHaveCount(2)
        ->and($failures->find('decoded-1')?->envelope?->message)
        ->toEqual(new TestCommand('failed'))
        ->and($failures->find('raw-1')?->payload)->toBe('{broken')
        ->and($failures->prune($clock->now()->modify('+500 milliseconds')))->toBe(1)
        ->and($failures->find('decoded-1'))->toBeNull()
        ->and($failures->remove('raw-1'))->toBeTrue()
        ->and($failures->clear())->toBe(0);
});

test('DBLayer failure retry claims exclude concurrent retries and recover after expiry', function (): void {
    [, , $failures, $clock] = omnibusDatabaseQueue();
    $failures->add(FailedMessage::decoded(
        'retry-claim',
        'work',
        new Envelope(new TestCommand('retry')),
        1,
        $clock->now(),
        RuntimeException::class,
        'failed',
    ));

    $stale = $failures->claimRetry('retry-claim', 1);
    expect(fn() => $failures->claimRetry('retry-claim', 1))
        ->toThrow(FailureRetryClaimUnavailable::class);

    $clock->advance('+2 seconds');
    $current = $failures->claimRetry('retry-claim', 1);

    expect($failures->releaseRetry($stale))->toBeFalse()
        ->and($failures->markRetrySent($stale))->toBeFalse()
        ->and($failures->markRetrySent($current))->toBeTrue()
        ->and(fn() => $failures->claimRetry('retry-claim', 1))
        ->toThrow(FailureRetryClaimUnavailable::class)
        ->and($failures->removeRetried($current))->toBeTrue()
        ->and($failures->find('retry-claim'))->toBeNull();
});

test('DBLayer failure re-failure resets stale retry state without allowing older writes to win', function (): void {
    [, , $failures, $clock] = omnibusDatabaseQueue();
    $first = FailedMessage::decoded(
        'refailure',
        'work',
        new Envelope(new TestCommand('first')),
        1,
        $clock->now(),
        RuntimeException::class,
        'first',
    );
    $failures->add($first);
    $claim = $failures->claimRetry('refailure');
    expect($failures->markRetrySent($claim))->toBeTrue();

    $clock->advance('+1 second');
    $second = FailedMessage::decoded(
        'refailure',
        'work',
        new Envelope(new TestCommand('second')),
        2,
        $clock->now(),
        DomainException::class,
        'second',
    );
    $failures->add($second);

    expect($failures->removeRetried($claim))->toBeFalse()
        ->and($failures->find('refailure')?->attempt)->toBe(2)
        ->and($failures->claimRetry('refailure')->failure->attempt)->toBe(2);

    $failures->add($first);
    expect($failures->find('refailure')?->attempt)->toBe(2);
});

test('DBLayer workflow store persists chain progress and batch cancellation', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $store->createChain('01CHAIN0000000000000000000', [
        new Envelope(new TestCommand('one')),
        new Envelope(new TestCommand('two')),
    ], 'work');

    $first = $store->claimPending('01CHAIN0000000000000000000', 100);
    expect($store->claimPending('01CHAIN0000000000000000000'))->toBe([]);
    expect(fn() => $store->confirmDispatched(
        '01CHAIN0000000000000000000',
        $first[0]->item->itemId,
        'stale-claim',
    ))->toThrow(LogicException::class);
    $store->confirmDispatched(
        '01CHAIN0000000000000000000',
        $first[0]->item->itemId,
        $first[0]->token,
    );
    $store->markHandled('01CHAIN0000000000000000000', $first[0]->item->itemId, 0);
    $state = $store->succeed('01CHAIN0000000000000000000', $first[0]->item->itemId, 0);
    $secondClaims = $store->claimPending('01CHAIN0000000000000000000');

    expect($state->state->succeeded)->toBe(1)
        ->and($secondClaims)->toHaveCount(1);

    $second = $secondClaims[0];
    $store->confirmDispatched(
        '01CHAIN0000000000000000000',
        $second->item->itemId,
        $second->token,
    );
    $store->markHandled('01CHAIN0000000000000000000', $second->item->itemId, 1);
    expect($store->succeed('01CHAIN0000000000000000000', $second->item->itemId, 1)->state->status)
        ->toBe(WorkflowStatus::Completed);

    $store->createBatch('01BATCH0000000000000000000', [
        new Envelope(new TestCommand('one')),
        new Envelope(new TestCommand('two')),
    ], 'work');
    $cancelled = $store->cancel('01BATCH0000000000000000000');
    expect($cancelled->state->status)->toBe(WorkflowStatus::Cancelled)
        ->and($cancelled->state->cancelled)->toBe(2)
        ->and($store->claimPending('01BATCH0000000000000000000'))->toBe([]);
});

test('DBLayer workflow domain failures escape without transaction replay', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $missingId = '01MISSINGWORKFLOW000000000';
    $beforeClaim = $connection->transactionStats()['total'] ?? 0;

    expect(fn() => $store->claimPending($missingId))->toThrow(WorkflowNotFound::class);
    $afterClaim = omnibusTransactionCounts($connection)['total'];

    expect(fn() => $store->succeed($missingId, '01MISSINGITEM0000000000000', 0))
        ->toThrow(WorkflowNotFound::class);
    $afterTransition = omnibusTransactionCounts($connection)['total'];

    expect($afterClaim - $beforeClaim)->toBe(1)
        ->and($afterTransition - $afterClaim)->toBe(1)
        ->and($connection->transactionLevel())->toBe(0);
});

test('same-connection DBLayer acknowledgement and workflow finalization are atomic', function (): void {
    [$connection, $transport, , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $coordinator = new WorkflowCoordinator($store, $transport);
    $scope = new WorkflowExecutionScope(new DirectExecutionScope(), $store);
    $workflowTransport = new WorkflowTransport($transport, $coordinator);
    $id = $coordinator->batch([new TestCommand('atomic')], 'work');
    $reservation = [...$workflowTransport->receive('work')][0];

    $scope->run($reservation->envelope(), static fn(): null => null);
    $workflowTransport->acknowledge($reservation);

    expect($workflowTransport->size('work'))->toBe(0)
        ->and($store->find($id)?->status)->toBe(WorkflowStatus::Completed)
        ->and($store->find($id)?->succeeded)->toBe(1);
});

test('DBLayer atomic settlement rolls back queue deletion unless the item is handled', function (): void {
    [$connection, $transport, , $clock, $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $coordinator = new WorkflowCoordinator($store, $transport);
    $id = $coordinator->batch([new TestCommand('not-handled')], 'work');
    $reservation = [...$transport->receive('work', visibilitySeconds: 1)][0];
    $transactionsBefore = omnibusTransactionCounts($connection)['total'];

    expect(fn() => $transport->acknowledgeWorkflow($reservation, $store))
        ->toThrow(WorkflowInconsistentDelivery::class);
    $transactionsAfter = omnibusTransactionCounts($connection)['total'];
    $clock->advance('+2 seconds');
    expect($transport->size('work'))->toBe(1)
        ->and($store->find($id)?->status)->toBe(WorkflowStatus::Running)
        ->and($transactionsAfter - $transactionsBefore)->toBe(1);
});

test('a stale DBLayer workflow reservation cannot settle newer ownership', function (): void {
    [$connection, $transport, , $clock, $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $coordinator = new WorkflowCoordinator($store, $transport);
    $scope = new WorkflowExecutionScope(new DirectExecutionScope(), $store);
    $id = $coordinator->batch([new TestCommand('stale')], 'work');
    $stale = [...$transport->receive('work', visibilitySeconds: 1)][0];
    $scope->run($stale->envelope(), static fn(): null => null);
    $clock->advance('+2 seconds');
    $current = [...$transport->receive('work')][0];

    expect(fn() => $transport->acknowledgeWorkflow($stale, $store))
        ->toThrow(InvalidReservation::class);
    $transport->acknowledgeWorkflow($current, $store);

    expect($store->find($id)?->status)->toBe(WorkflowStatus::Completed)
        ->and($transport->size('work'))->toBe(0);
});

test('transparent transport decorators preserve DBLayer atomic workflow settlement', function (string $decorators): void {
    [$connection, $transport, , $clock, $serializer] = omnibusDatabaseQueue();
    $sink = new class implements TelemetrySink {
        #[\Override]
        public function record(string $metric, float|int $value, array $attributes = []): void {}
    };
    $decorated = match ($decorators) {
        'unique' => new UniqueTransport($transport, new InMemoryLockProvider()),
        'observed' => new ObservedTransport($transport, $sink, $clock, 'database'),
        'combined' => new ObservedTransport(
            new UniqueTransport($transport, new InMemoryLockProvider()),
            $sink,
            $clock,
            'database',
        ),
        default => throw new InvalidArgumentException('Unknown transport decorator scenario.'),
    };
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $coordinator = new WorkflowCoordinator($store, $decorated);
    $scope = new WorkflowExecutionScope(new DirectExecutionScope(), $store);
    $workflowTransport = new WorkflowTransport($decorated, $coordinator);
    $id = $coordinator->batch([new TestCommand($decorators)], 'work');
    $reservation = [...$workflowTransport->receive('work')][0];
    $scope->run($reservation->envelope(), static fn(): null => null);
    $workflowTransport->acknowledge($reservation);

    expect($workflowTransport->size('work'))->toBe(0)
        ->and($store->find($id)?->status)->toBe(WorkflowStatus::Completed);
})->with(['unique', 'observed', 'combined']);

test('poison workflow payloads terminalize by durable message metadata without decoding stamps', function (string $kind): void {
    [$connection, $transport, $failures, $clock, $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $coordinator = new WorkflowCoordinator($store, $transport);
    $id = $kind === 'chain'
        ? $coordinator->chain([new TestCommand('poison'), new TestCommand('later')], 'work')
        : $coordinator->batch([new TestCommand('poison'), new TestCommand('other')], 'work');
    $row = $connection->select(
        'SELECT id, message_id FROM omnibus_messages WHERE queue_name = ? ORDER BY id ASC LIMIT 1',
        ['work'],
    )[0];
    $messageId = $row['message_id'] ?? null;
    if (!is_string($messageId) || $messageId === '') {
        throw new RuntimeException('Missing durable message identity.');
    }
    $item = $store->findItemByMessageId($messageId)
        ?? throw new RuntimeException('Workflow item metadata was not persisted.');
    $connection->update('UPDATE omnibus_messages SET payload = ? WHERE id = ?', ['{broken', $row['id']]);
    $consumer = new Consumer(
        new WorkflowTransport($transport, $coordinator),
        new HandlerInvoker(new HandlerMap([])),
        new ExponentialRetryStrategy(),
        new WorkflowFailureStore($failures, $coordinator),
        $clock,
    );

    $result = $consumer->run('work');
    $coordinator->failMessage($messageId);

    expect($result->failed)->toBe(1)
        ->and($failures->find($messageId)?->payload)->toBe('{broken')
        ->and($store->itemStatus($id, $item->itemId, $item->index))->toBe(WorkflowItemStatus::Failed)
        ->and($store->find($id)?->status)->toBe(WorkflowStatus::Failed);
})->with(['chain', 'batch']);


test('malformed DB storage wrappers become poison without stranding healthy neighbors', function (): void {
    [$connection, $transport, $failures, $clock] = omnibusDatabaseQueue();
    $stored = '~omnibus:b64:v1~%%%';
    $connection->insert(
        'INSERT INTO omnibus_messages (id, message_id, queue_name, payload, available_at, attempts, reserved_until, receipt, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, ?)',
        ['00000000000000000000000001', 'corrupt-wrapper', 'work', $stored, 0, 0],
    );
    $transport->send(new Envelope(new TestCommand('healthy-neighbor')), 'work');
    $handled = 0;
    $consumer = new Consumer(
        $transport,
        new HandlerInvoker(new HandlerMap([
            TestCommand::class => static function () use (&$handled): void {
                $handled++;
            },
        ])),
        new ExponentialRetryStrategy(maximumAttempts: 1),
        $failures,
        $clock,
    );

    $result = $consumer->run('work', 2);
    $storedFailures = $failures->all();

    expect($result->received)->toBe(2)
        ->and($result->succeeded)->toBe(1)
        ->and($result->failed)->toBe(1)
        ->and($handled)->toBe(1)
        ->and($transport->size('work'))->toBe(0)
        ->and($storedFailures)->toHaveCount(1)
        ->and($storedFailures[0]->payload)->toBe($stored);
});

test('corrupt stored failure wrappers remain bounded and inspectable', function (): void {
    [$connection, , $failures] = omnibusDatabaseQueue(maxParamBytes: 400_000);
    $stored = '~omnibus:b64:v1~' . str_repeat('%', 300_000);
    $connection->insert(
        'INSERT INTO omnibus_failures (id, queue_name, payload, payload_kind, payload_truncated, attempt, failed_at, failure_class, reason, retry_status, retry_token, retry_until) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)',
        [
            'corrupt-stored-failure',
            'work',
            $stored,
            'envelope',
            0,
            1,
            0,
            RuntimeException::class,
            'original failure',
            'failed',
        ],
    );

    $failure = $failures->all()[0];

    expect($failure->envelope)->toBeNull()
        ->and($failure->payload)->toBe(substr($stored, 0, 262_144))
        ->and($failure->payloadTruncated)->toBeTrue()
        ->and($failure->failureClass)->toBe(RuntimeException::class)
        ->and($failure->reason)->toBe('original failure');
});

test('atomic DB workflow settlement rejects ambiguous workflow identity without mutation', function (): void {
    [$connection, $transport, , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $workflowId = str_repeat('w', 26);
    $store->createBatch($workflowId, [new Envelope(new TestCommand('atomic'))], 'work');
    $claim = $store->claimPending($workflowId)[0];
    $store->confirmDispatched($workflowId, $claim->item->itemId, $claim->token);
    $store->markHandled($workflowId, $claim->item->itemId, 0);
    $ambiguous = $claim->item->envelope->with(new ChainStamp(
        str_repeat('c', 26),
        str_repeat('i', 26),
        0,
    ));
    $transport->send($ambiguous, 'work');
    $reservation = [...$transport->receive('work')][0];

    expect(fn() => $transport->acknowledgeWorkflow($reservation, $store))
        ->toThrow(WorkflowInconsistentDelivery::class)
        ->and($store->itemStatus($workflowId, $claim->item->itemId, 0))
        ->toBe(WorkflowItemStatus::Handled);

    $transport->release($reservation);
});

test('durable workflow creation rejects duplicate message identities atomically', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $workflowId = str_repeat('q', 26);
    $duplicate = new Envelope(
        new TestCommand('duplicate'),
        [new MessageIdStamp('durable-workflow-message')],
    );

    expect(fn() => $store->createBatch($workflowId, [$duplicate, $duplicate], 'work'))
        ->toThrow(TransactionException::class)
        ->and($store->find($workflowId))->toBeNull()
        ->and($store->findItemByMessageId('durable-workflow-message'))->toBeNull();
});

test('DBLayer pruning preserves in-flight and sent retry reconciliation state', function (): void {
    [, , $failures, $clock] = omnibusDatabaseQueue();
    foreach (['prune-free', 'prune-active', 'prune-sent'] as $id) {
        $failures->add(FailedMessage::decoded(
            $id,
            'work',
            new Envelope(new TestCommand($id)),
            1,
            $clock->now()->modify('-2 days'),
            RuntimeException::class,
            'failed',
        ));
    }
    $active = $failures->claimRetry('prune-active');
    $sent = $failures->claimRetry('prune-sent');
    expect($failures->markRetrySent($sent))->toBeTrue()
        ->and($failures->prune($clock->now()))->toBe(1)
        ->and($failures->find('prune-free'))->toBeNull()
        ->and($failures->find('prune-active'))->not->toBeNull()
        ->and($failures->find('prune-sent'))->not->toBeNull()
        ->and($failures->releaseRetry($active))->toBeTrue()
        ->and($failures->prune($clock->now()))->toBe(1)
        ->and($failures->removeRetried($sent))->toBeTrue();
});

test('database decode cancellation leaves the reservation recoverable after visibility expiry', function (): void {
    [$connection, $transport, $failures, $clock, $serializer] = omnibusDatabaseQueue();
    $failure = new CancelledException(CancellationReason::HOST_CANCELLED);
    $cancelled = new CallbackEnvelopeSerializer(
        static fn(): never => throw $failure,
        $serializer->encode(...),
    );
    $interrupted = new DBLayerTransport($connection, $cancelled, $clock);
    $transport->send(new Envelope(new TestCommand('recover')), 'work');

    expect(fn() => [...$interrupted->receive('work', 1, 1.0)])->toThrow(CancelledException::class)
        ->and($transport->size('work'))->toBe(0)
        ->and($failures->all())->toBe([]);
    $clock->advance('+2 seconds');
    $reservation = [...$transport->receive('work')][0];
    expect($reservation->attempt)->toBe(2)
        ->and($reservation->envelope()->message)->toEqual(new TestCommand('recover'));
    $transport->acknowledge($reservation);
    expect($transport->size('work'))->toBe(0);
});

test('DBLayer workflow creation rolls back earlier insert chunks after a later failure', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue(16);
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $workflowId = 'chunk-rollback';
    $envelope = new Envelope(new TestCommand('duplicate'), [new MessageIdStamp('chunk-duplicate')]);

    expect(fn() => $store->createBatch($workflowId, [$envelope, $envelope], 'work'))
        ->toThrow(TransactionException::class)
        ->and($store->find($workflowId))->toBeNull()
        ->and($store->findItemByMessageId('chunk-duplicate'))->toBeNull();

    $store->createBatch($workflowId, [$envelope], 'work');
    expect($store->find($workflowId)?->total)->toBe(1)
        ->and($store->claimPending($workflowId))->toHaveCount(1);
});

test('DBLayer rejects mismatched stored workflow message identities before dispatch', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $workflowId = 'identity-corruption';
    $store->createBatch($workflowId, [
        new Envelope(new TestCommand('work'), [new MessageIdStamp('original-message')]),
    ], 'work');
    $connection->update(
        'UPDATE omnibus_workflow_items SET message_id = ? WHERE workflow_id = ?',
        ['corrupt-message', $workflowId],
    );

    expect(fn() => $store->findItemByMessageId('corrupt-message'))
        ->toThrow(\UnexpectedValueException::class)
        ->and(fn() => $store->claimPending($workflowId))->toThrow(TransactionException::class);

    $connection->update(
        'UPDATE omnibus_workflow_items SET message_id = ? WHERE workflow_id = ?',
        ['original-message', $workflowId],
    );
    $claims = $store->claimPending($workflowId);
    expect($claims)->toHaveCount(1)
        ->and($claims[0]->item->envelope->last(MessageIdStamp::class)?->id)->toBe('original-message');
});

test('failure-store decoding propagates host cancellation and retains bounded retry ownership', function (): void {
    [$connection, , $failures, $clock, $serializer] = omnibusDatabaseQueue();
    $failure = new CancelledException(CancellationReason::HOST_CANCELLED);
    $cancelled = new CallbackEnvelopeSerializer(
        static fn(): never => throw $failure,
        $serializer->encode(...),
    );
    $interrupted = new DBLayerFailureStore($connection, $cancelled, clock: $clock);
    $failures->add(FailedMessage::decoded(
        'cancelled-hydration',
        'work',
        new Envelope(new TestCommand('recover')),
        1,
        $clock->now(),
        RuntimeException::class,
        'failed',
    ));

    expect(fn() => $interrupted->find('cancelled-hydration'))->toThrow(CancelledException::class)
        ->and(fn() => $interrupted->all())->toThrow(CancelledException::class)
        ->and(fn() => $interrupted->claimRetry('cancelled-hydration', 1.0))->toThrow(CancelledException::class)
        ->and(fn() => $failures->claimRetry('cancelled-hydration', 1.0))->toThrow(FailureRetryClaimUnavailable::class);

    $clock->advance('+2 seconds');
    $claim = $failures->claimRetry('cancelled-hydration', 1.0);
    expect($claim->failure->envelope?->message)->toEqual(new TestCommand('recover'))
        ->and($failures->releaseRetry($claim))->toBeTrue();
});

test('database workflow creation rejects malformed text identifiers before persistence', function (): void {
    [$connection, , , , $serializer] = omnibusDatabaseQueue();
    $store = new DBLayerWorkflowStore($connection, $serializer);
    $messages = [new Envelope(new TestCommand('work'))];
    expect(fn() => $store->createBatch("invalid\xFF", $messages, 'work'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $store->createChain("invalid\0id", $messages, 'work'))->toThrow(InvalidArgumentException::class);

    $store->createBatch('workflow-é', $messages, 'work');
    expect($store->find('workflow-é')?->total)->toBe(1);
});
