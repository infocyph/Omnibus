<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Integration;

use DateTimeImmutable;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\DBLayer\Events\DatabaseEvents\QueryExecuting;
use Infocyph\DBLayer\Events\Events;
use Infocyph\DBLayer\Exceptions\TransactionException;
use Infocyph\Omnibus\Consumer\DirectExecutionScope;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Integration\DBLayer\AfterCommitDispatcher;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerFailureStore;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerTransport;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerWorkflowStore;
use Infocyph\Omnibus\Integration\DBLayer\QueueSchema;
use Infocyph\Omnibus\Integration\DBLayer\SqlIdentifier;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Tests\Fixtures\BinaryEnvelopeSerializer;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Omnibus\Workflow\WorkflowCoordinator;
use Infocyph\Omnibus\Workflow\WorkflowExecutionScope;
use Infocyph\Omnibus\Workflow\WorkflowItemStatus;
use Infocyph\Omnibus\Workflow\WorkflowState;
use Infocyph\Omnibus\Workflow\WorkflowStatus;
use Infocyph\Omnibus\Workflow\WorkflowTransport;
use JsonException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * @return array<string, mixed>|null
 * @throws LogicException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Infocyph\DBLayer\Exceptions\QueryException
 * @throws \Infocyph\Runwire\Exception\CancelledException
 * @throws Throwable
 */
function omnibusServiceDatabase(string $driver): ?array
{
    $pdoDriver = match ($driver) {
        'mysql', 'mariadb' => 'mysql',
        'pgsql' => 'pgsql',
        'mssql' => 'sqlsrv',
        default => $driver,
    };
    if (!in_array($pdoDriver, PDO::getAvailableDrivers(), true)) {
        return null;
    }

    $database = getenv('IC_SERVICE_DATABASE');
    $serviceUsername = getenv('IC_SERVICE_USERNAME');
    $servicePassword = getenv('IC_SERVICE_PASSWORD');
    if (!is_string($database) || $database === '') {
        return null;
    }

    $username = $driver === 'mssql' ? getenv('IC_MSSQL_USER') : $serviceUsername;
    $password = $driver === 'mssql' ? getenv('IC_MSSQL_PASSWORD') : $servicePassword;
    if (!is_string($username) || $username === '') {
        return null;
    }

    $config = [
        'driver' => $driver,
        'host' => '127.0.0.1',
        'port' => match ($driver) {
            'mysql' => 3306,
            'mariadb' => 3308,
            'pgsql' => 5432,
            'mssql' => 1433,
            default => 0,
        },
        'database' => $database,
        'username' => $username,
        'password' => is_string($password) ? $password : '',
    ];
    if ($driver === 'mssql') {
        $config['encrypt'] = true;
        $config['trust_server_certificate'] = true;
        omnibusEnsureMssqlDatabase($config);
    }

    return $config;
}

/**
 * @param array<string, mixed> $config
 * @throws LogicException
 * @throws \InvalidArgumentException
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException
 * @throws \Infocyph\DBLayer\Exceptions\QueryException
 * @throws \Infocyph\Runwire\Exception\CancelledException
 * @throws Throwable
 */
function omnibusEnsureMssqlDatabase(array $config): void
{
    $database = $config['database'] ?? null;
    if (!is_string($database) || $database === '') {
        throw new LogicException('The MSSQL service database name is required.');
    }
    $quotedDatabase = SqlIdentifier::quote($database, 'mssql');

    $adminConfig = $config;
    $adminConfig['database'] = 'master';
    $connection = new Connection(ConnectionConfig::fromArray($adminConfig));
    $lockName = 'omnibus-test-database-' . hash('sha256', $database);
    $locked = false;

    try {
        $connection->statement(
            <<<'SQL'
            SET NOCOUNT ON;
            DECLARE @lock_result int;
            EXEC @lock_result = sys.sp_getapplock
                @Resource = ?,
                @LockMode = 'Exclusive',
                @LockOwner = 'Session',
                @LockTimeout = 30000;
            IF @lock_result < 0
                THROW 51000, 'Failed to lock MSSQL test database initialization.', 1;
            SQL,
            [$lockName],
        );
        $locked = true;

        if ($connection->scalar('SELECT DB_ID(?)', [$database]) === null) {
            $connection->statement(sprintf('CREATE DATABASE %s', $quotedDatabase));
        }
    } finally {
        try {
            if ($locked) {
                $connection->statement(
                    'EXEC sys.sp_releaseapplock @Resource = ?, @LockOwner = \'Session\'',
                    [$lockName],
                );
            }
        } finally {
            $connection->disconnect();
        }
    }
}

$omnibusServiceDrivers = IntegrationEnvironment::configuredDatabaseDrivers([
    'mysql',
    'mariadb',
    'pgsql',
    'mssql',
]);
if ($omnibusServiceDrivers !== []) {
    test('durable lifecycle runs on each configured service database', function (string $driver): void {
        $config = omnibusServiceDatabase($driver);
        if ($config === null) {
            throw new RuntimeException(sprintf('%s service database must be configured for this integration test.', $driver));
        }

        $connection = new Connection(ConnectionConfig::fromArray($config));
        $tables = [
            'queue' => 'omnibus_matrix_messages',
            'failures' => 'omnibus_matrix_failures',
            'workflows' => 'omnibus_matrix_workflows',
            'items' => 'omnibus_matrix_workflow_items',
        ];
        foreach (array_reverse($tables) as $table) {
            $connection->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        try {
            foreach (QueueSchema::statements(
                $driver,
                $tables['queue'],
                $tables['failures'],
                $tables['workflows'],
                $tables['items'],
            ) as $statement) {
                $connection->statement($statement);
            }

            $serializer = BinaryEnvelopeSerializer::make();
            $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
            $transport = new DBLayerTransport($connection, $serializer, $clock, $tables['queue']);
            $storedPoison = '~omnibus:b64:v1~%%%';
            $connection->insert(
                sprintf(
                    'INSERT INTO %s (id, message_id, queue_name, payload, available_at, attempts, reserved_until, receipt, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, ?)',
                    $tables['queue'],
                ),
                ['00000000000000000000000001', 'matrix-poison', 'work', $storedPoison, 0, 0],
            );
            $transport->send(new Envelope(new TestCommand($driver)), 'work');
            $reservations = [...$transport->receive('work', 2)];
            $poison = $reservations[0];
            $reservation = $reservations[1];
            $transport->reject($poison);
            $transport->acknowledge($reservation);

            $failures = new DBLayerFailureStore($connection, $serializer, $tables['failures']);
            $rawPayload = "\x00\xFFraw-\x80" . $driver;
            $failures->add(FailedMessage::undecodable(
                'binary-failure',
                'work',
                $rawPayload,
                1,
                $clock->now(),
                (new class extends \RuntimeException {})::class,
                "binary\xFF\0payload",
            ));
            $workflows = new DBLayerWorkflowStore(
                $connection,
                $serializer,
                $tables['workflows'],
                $tables['items'],
            );
            $workflows->createBatch(
                '01DRIVERMATRIX000000000000',
                [new Envelope(new TestCommand('workflow'))],
                'work',
            );
            $claim = $workflows->claimPending('01DRIVERMATRIX000000000000')[0];
            $workflows->confirmDispatched(
                '01DRIVERMATRIX000000000000',
                $claim->item->itemId,
                $claim->token,
            );
            $workflows->markHandled(
                '01DRIVERMATRIX000000000000',
                $claim->item->itemId,
                $claim->item->index,
            );
            $transition = $workflows->succeed(
                '01DRIVERMATRIX000000000000',
                $claim->item->itemId,
                0,
            );

            $duplicateWorkflowId = '01DRIVERDUPLICATE000000000';
            $duplicateEnvelope = new Envelope(
                new TestCommand('duplicate-workflow-message'),
                [new MessageIdStamp('matrix-duplicate-message')],
            );
            expect(fn() => $workflows->createBatch(
                $duplicateWorkflowId,
                [$duplicateEnvelope, $duplicateEnvelope],
                'work',
            ))->toThrow(TransactionException::class)
                ->and($workflows->find($duplicateWorkflowId))->toBeNull()
                ->and($workflows->findItemByMessageId('matrix-duplicate-message'))->toBeNull();

            expect($reservations)->toHaveCount(2)
                ->and($poison->decodingFailure()?->payload)->toBe($storedPoison)
                ->and($reservation->envelope()->message)->toEqual(new TestCommand($driver))
                ->and($transport->size('work'))->toBe(0)
                ->and($failures->find('binary-failure')?->payload)->toBe($rawPayload)
                ->and($failures->find('binary-failure')?->failureClass)->toBe(\RuntimeException::class . '@anonymous')
                ->and($failures->find('binary-failure')?->reason)->toBe("binary\u{FFFD}\u{FFFD}payload")
                ->and($transition->state->succeeded)->toBe(1);
        } finally {
            foreach (array_reverse($tables) as $table) {
                $connection->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
            $connection->resetRuntimeStateForReuse();
            $connection->disconnect();
        }
    })->with($omnibusServiceDrivers);
}

if ($omnibusServiceDrivers !== []) {
    test('relay rollback follows the actual database connection owner', function (string $driver): void {
        $config = omnibusServiceDatabase($driver);
        if ($config === null) {
            throw new RuntimeException('Missing relay ownership database configuration.');
        }

        $owner = new Connection(ConnectionConfig::fromArray($config));
        $independent = new Connection(ConnectionConfig::fromArray($config));
        $tables = ['omnibus_relay_messages', 'omnibus_relay_failures', 'omnibus_relay_workflows', 'omnibus_relay_items'];
        $outbox = 'omnibus_relay_outbox';
        foreach ([$outbox, ...array_reverse($tables)] as $table) {
            $owner->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        try {
            foreach (QueueSchema::statements($driver, ...$tables) as $statement) {
                $owner->statement($statement);
            }
            $owner->statement('CREATE TABLE omnibus_relay_outbox (id INTEGER PRIMARY KEY, sent INTEGER NOT NULL)');
            $owner->insert('INSERT INTO omnibus_relay_outbox (id, sent) VALUES (?, ?)', [1, 0]);
            $serializer = TestSerializer::make();
            $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
            $sameTransport = new DBLayerTransport($owner, $serializer, $clock, $tables[0]);
            $independentTransport = new DBLayerTransport($independent, $serializer, $clock, $tables[0]);
            $sameBus = new MessageBus(
                new RouteMap([TestCommand::class => new Route('relay', 'same-owner')]),
                new TransportRegistry(['relay' => $sameTransport]),
            );
            $independentBus = new MessageBus(
                new RouteMap([TestCommand::class => new Route('relay', 'independent-owner')]),
                new TransportRegistry(['relay' => $independentTransport]),
            );

            // Queue and outbox share a transaction owner: both writes roll back.
            $owner->begin();
            try {
                $sameBus->dispatch(new TestCommand('same-owner rollback'));
                $owner->update('UPDATE omnibus_relay_outbox SET sent = 1 WHERE id = ?', [1]);
                expect($sameTransport->size('same-owner'))->toBe(1);
            } finally {
                $owner->rollBack();
            }
            expect($independentTransport->size('same-owner'))->toBe(0)
                ->and($owner->scalar('SELECT sent FROM omnibus_relay_outbox WHERE id = 1'))->toBeIn([0, '0']);

            // Positive control: an independent connection commits its own publication.
            $owner->begin();
            try {
                $independentBus->dispatch(new TestCommand('independent-owner publication'));
                $owner->update('UPDATE omnibus_relay_outbox SET sent = 1 WHERE id = ?', [1]);
            } finally {
                $owner->rollBack();
            }
            expect($independentTransport->size('independent-owner'))->toBe(1)
                ->and($owner->scalar('SELECT sent FROM omnibus_relay_outbox WHERE id = 1'))->toBeIn([0, '0']);

            // Explicitly borrow the outbox transaction for deferred publication.
            $dispatcher = new AfterCommitDispatcher($owner, $independentBus);
            $owner->begin();
            try {
                $dispatcher->dispatch(new TestCommand('deferred rollback'));
                $owner->update('UPDATE omnibus_relay_outbox SET sent = 1 WHERE id = ?', [1]);
                expect($independentTransport->size('independent-owner'))->toBe(1);
            } finally {
                $owner->rollBack();
            }
            expect($independentTransport->size('independent-owner'))->toBe(1)
                ->and($owner->scalar('SELECT sent FROM omnibus_relay_outbox WHERE id = 1'))->toBeIn([0, '0']);

            $owner->transaction(function () use ($owner, $dispatcher, $independentTransport): void {
                $dispatcher->dispatch(new TestCommand('deferred commit'));
                $owner->update('UPDATE omnibus_relay_outbox SET sent = 1 WHERE id = ?', [1]);
                expect($independentTransport->size('independent-owner'))->toBe(1);
            });
            expect($independentTransport->size('independent-owner'))->toBe(2)
                ->and($owner->scalar('SELECT sent FROM omnibus_relay_outbox WHERE id = 1'))->toBeIn([1, '1']);

            $reservations = [...$independentTransport->receive('independent-owner', 2)];
            expect($reservations)->toHaveCount(2);
            $values = [];
            foreach ($reservations as $reservation) {
                $message = $reservation->envelope()->message;
                if (!$message instanceof TestCommand) {
                    throw new RuntimeException('Unexpected relay message.');
                }
                $values[] = $message->value;
                $independentTransport->acknowledge($reservation);
            }
            sort($values);
            expect($values)->toBe(['deferred commit', 'independent-owner publication'])
                ->and($independentTransport->size('independent-owner'))->toBe(0);
        } finally {
            $independent->resetRuntimeStateForReuse();
            $independent->disconnect();
            foreach ([$outbox, ...array_reverse($tables)] as $table) {
                $owner->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
            $owner->resetRuntimeStateForReuse();
            $owner->disconnect();
        }
    })->with($omnibusServiceDrivers);
}

$replicaDatabase = getenv('IC_SERVICE_REPLICA_DATABASE');
$omnibusReplicaDrivers = array_values(array_intersect(
    ['mysql', 'mariadb', 'pgsql'],
    $omnibusServiceDrivers,
));
if (is_string($replicaDatabase) && $replicaDatabase !== '' && $omnibusReplicaDrivers !== []) {
    test('mutation decisions remain writer-affine with a deliberately lagging replica', function (string $driver): void {
        $config = omnibusServiceDatabase($driver);
        if ($config === null) {
            throw new RuntimeException(sprintf('%s service database must be configured for the replica-affinity test.', $driver));
        }
        $replicaDatabase = getenv('IC_SERVICE_REPLICA_DATABASE');
        if (!is_string($replicaDatabase) || $replicaDatabase === '') {
            throw new RuntimeException('Replica-affinity test registered without IC_SERVICE_REPLICA_DATABASE.');
        }

        $config['read'] = [[
            'host' => $config['host'],
            'port' => $config['port'],
            'database' => $replicaDatabase,
            'username' => $config['username'],
            'password' => $config['password'],
        ]];
        $connection = new Connection(ConnectionConfig::fromArray($config));
        $tables = [
            'queue' => 'omnibus_affinity_messages',
            'failures' => 'omnibus_affinity_failures',
            'workflows' => 'omnibus_affinity_workflows',
            'items' => 'omnibus_affinity_items',
        ];
        foreach (array_reverse($tables) as $table) {
            $connection->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        try {
            foreach (QueueSchema::statements(
                $driver,
                $tables['queue'],
                $tables['failures'],
                $tables['workflows'],
                $tables['items'],
            ) as $statement) {
                $connection->statement($statement);
            }
            $replicaLagProved = false;
            try {
                $connection->select(sprintf('SELECT COUNT(*) FROM %s', $tables['queue']));
            } catch (Throwable) {
                $replicaLagProved = true;
            }
            if (!$replicaLagProved) {
                throw new RuntimeException('Replica must intentionally omit the affinity test tables.');
            }

            $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
            $serializer = TestSerializer::make();
            $transport = new DBLayerTransport($connection, $serializer, $clock, $tables['queue']);
            $store = new DBLayerWorkflowStore(
                $connection,
                $serializer,
                $tables['workflows'],
                $tables['items'],
                $clock,
            );
            $failures = new DBLayerFailureStore($connection, $serializer, $tables['failures']);
            $coordinator = new WorkflowCoordinator($store, $transport);
            $workflowTransport = new WorkflowTransport($transport, $coordinator);
            $scope = new WorkflowExecutionScope(new DirectExecutionScope(), $store);
            $id = $coordinator->batch([new TestCommand('writer')], 'work');
            $reservation = [...$workflowTransport->receive('work')][0];
            $scope->run($reservation->envelope(), static fn(): null => null);
            $workflowTransport->acknowledge($reservation);
            $failures->add(FailedMessage::decoded(
                'writer-failure',
                'work',
                new Envelope(new TestCommand('failed')),
                1,
                $clock->now(),
                RuntimeException::class,
                'failure',
            ));

            $result = $connection->transaction(
                static fn(): array => [$store->find($id), $failures->find('writer-failure')],
            );
            if (!is_array($result) || !array_is_list($result) || count($result) !== 2) {
                throw new RuntimeException('Invalid writer-affinity transaction result.');
            }
            $state = $result[0];
            $failure = $result[1];
            if (!$state instanceof WorkflowState) {
                throw new RuntimeException('Expected durable workflow state from writer.');
            }
            if (!$failure instanceof FailedMessage) {
                throw new RuntimeException('Expected durable failure record from writer.');
            }
            expect($state->status)->toBe(WorkflowStatus::Completed)
                ->and($failure->id)->toBe('writer-failure');
        } finally {
            foreach (array_reverse($tables) as $table) {
                $connection->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
            $connection->resetRuntimeStateForReuse();
            $connection->disconnect();
        }
    })->with($omnibusReplicaDrivers);
}


if ($omnibusServiceDrivers !== []) {
    test('workflow claims and terminal transitions remain coherent across service connections', function (string $driver): void {
        $config = omnibusServiceDatabase($driver);
        if ($config === null) {
            throw new RuntimeException(sprintf('%s service database must be configured for this integration test.', $driver));
        }

        $first = new Connection(ConnectionConfig::fromArray($config));
        $second = new Connection(ConnectionConfig::fromArray($config));
        $tables = [
            'queue' => 'omnibus_concurrency_messages',
            'failures' => 'omnibus_concurrency_failures',
            'workflows' => 'omnibus_concurrency_workflows',
            'items' => 'omnibus_concurrency_items',
        ];
        foreach (array_reverse($tables) as $table) {
            $first->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
        }

        try {
            foreach (QueueSchema::statements(
                $driver,
                $tables['queue'],
                $tables['failures'],
                $tables['workflows'],
                $tables['items'],
            ) as $statement) {
                $first->statement($statement);
            }
            $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
            $serializer = TestSerializer::make();
            $storeA = new DBLayerWorkflowStore(
                $first,
                $serializer,
                $tables['workflows'],
                $tables['items'],
                $clock,
            );
            $storeB = new DBLayerWorkflowStore(
                $second,
                $serializer,
                $tables['workflows'],
                $tables['items'],
                $clock,
            );
            $id = str_repeat('b', 26);
            $storeA->createBatch($id, [
                new Envelope(new TestCommand('one')),
                new Envelope(new TestCommand('two')),
            ], 'work');
            $claimA = $storeA->claimPending($id, 1)[0];
            $claimB = $storeB->claimPending($id, 1)[0];
            expect($claimB->item->itemId)->not->toBe($claimA->item->itemId);
            $storeA->confirmDispatched($id, $claimA->item->itemId, $claimA->token);
            $storeB->confirmDispatched($id, $claimB->item->itemId, $claimB->token);
            $storeA->markHandled($id, $claimA->item->itemId, $claimA->item->index);
            $storeB->markHandled($id, $claimB->item->itemId, $claimB->item->index);
            $storeA->succeed($id, $claimA->item->itemId, $claimA->item->index);
            $terminal = $storeB->succeed($id, $claimB->item->itemId, $claimB->item->index);
            $duplicate = $storeA->succeed($id, $claimA->item->itemId, $claimA->item->index);

            expect($terminal->state->status)->toBe(WorkflowStatus::Completed)
                ->and($terminal->state->succeeded)->toBe(2)
                ->and($duplicate->itemChanged)->toBeFalse();

            $chainId = str_repeat('c', 26);
            $storeA->createChain($chainId, [
                new Envelope(new TestCommand('first')),
                new Envelope(new TestCommand('blocked')),
            ], 'work');
            $chainClaim = $storeA->claimPending($chainId)[0];
            expect($storeB->claimPending($chainId))->toBe([]);
            $storeA->releaseDispatchClaim($chainId, $chainClaim->item->itemId, $chainClaim->token);

            $staleId = str_repeat('s', 26);
            $storeA->createBatch($staleId, [new Envelope(new TestCommand('stale'))], 'work');
            $stale = $storeA->claimPending($staleId, leaseSeconds: 1)[0];
            $clock->advance('+2 seconds');
            $current = $storeB->claimPending($staleId)[0];
            expect(fn() => $storeA->confirmDispatched($staleId, $stale->item->itemId, $stale->token))
                ->toThrow(LogicException::class)
                ->and(fn() => $storeA->releaseDispatchClaim($staleId, $stale->item->itemId, $stale->token))
                ->toThrow(LogicException::class);
            $storeB->confirmDispatched($staleId, $current->item->itemId, $current->token);
            expect($storeA->itemStatus($staleId, $current->item->itemId, 0))
                ->toBe(WorkflowItemStatus::Dispatched);
        } finally {
            foreach (array_reverse($tables) as $table) {
                $first->statement(sprintf('DROP TABLE IF EXISTS %s', $table));
            }
            $first->resetRuntimeStateForReuse();
            $second->resetRuntimeStateForReuse();
            $first->disconnect();
            $second->disconnect();
        }
    })->with($omnibusServiceDrivers);
}

$omnibusFailureRaceDrivers = ['sqlite', ...$omnibusServiceDrivers];

test('concurrent first failure inserts preserve the newest generation and retry claim', function (
    string $driver,
    bool $firstIsNewer,
    bool $orderByTime,
): void {
    $database = tempnam(sys_get_temp_dir(), 'omnibus-failure-race-');
    if ($database === false) {
        throw new RuntimeException('Unable to allocate failure-race database.');
    }
    $config = $driver === 'sqlite'
        ? ['driver' => 'sqlite', 'database' => $database]
        : omnibusServiceDatabase($driver);
    if ($config === null) {
        unlink($database);
        throw new RuntimeException(sprintf('%s service database must be configured for this integration test.', $driver));
    }
    $first = new Connection(ConnectionConfig::fromArray($config));
    $second = new Connection(ConnectionConfig::fromArray($config));
    $tables = ['omnibus_race_queue', 'omnibus_race_failures', 'omnibus_race_workflows', 'omnibus_race_items'];
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $storeA = new DBLayerFailureStore($first, TestSerializer::make(), $tables[1], $clock);
    $storeB = new DBLayerFailureStore($second, TestSerializer::make(), $tables[1], $clock);
    $failure = static fn(int $attempt): FailedMessage => FailedMessage::decoded(
        'concurrent-first-failure',
        'work',
        new Envelope(new TestCommand('generation-' . $attempt)),
        $orderByTime ? 1 : $attempt,
        $clock->now()->modify('+' . $attempt . ' seconds'),
        RuntimeException::class,
        'generation-' . $attempt,
    );
    $interleaved = false;
    $claim = null;
    $listenerFailure = null;
    $listener = static function (QueryExecuting $event) use (
        $first, $storeB, $failure, $firstIsNewer, &$interleaved, &$claim, &$listenerFailure,
    ): void {
        if ($event->connection !== $first || $interleaved
            || preg_match('/^(INSERT|MERGE)\b/i', $event->sql) !== 1) {
            return;
        }
        $interleaved = true;
        try {
            $storeB->add($failure($firstIsNewer ? 1 : 2));
            $claim = $storeB->claimRetry('concurrent-first-failure');
        } catch (Throwable $error) {
            $listenerFailure = $error;
        }
    };
    try {
        foreach (array_reverse($tables) as $table) {
            $first->statement('DROP TABLE IF EXISTS ' . $table);
        }
        foreach (QueueSchema::statements($driver, ...$tables) as $statement) {
            $first->statement($statement);
        }
        Events::listen('db.query.executing', $listener);
        $storeA->add($failure($firstIsNewer ? 2 : 1));
        if ($listenerFailure !== null) {
            throw $listenerFailure;
        }
        expect($interleaved)->toBeTrue()
            ->and($claim)->not->toBeNull()
            ->and($storeA->find('concurrent-first-failure')?->attempt)->toBe($orderByTime ? 1 : 2)
            ->and($storeA->find('concurrent-first-failure')?->reason)->toBe('generation-2');
        if ($claim === null) {
            throw new RuntimeException('The competing retry claim was not created.');
        }
        expect($storeB->markRetrySent($claim))->toBe(!$firstIsNewer);
        if ($firstIsNewer) {
            expect($storeA->claimRetry('concurrent-first-failure')->failure->attempt)->toBe($orderByTime ? 1 : 2);
        }
    } finally {
        Events::forget('db.query.executing', $listener);
        foreach (array_reverse($tables) as $table) {
            $first->statement('DROP TABLE IF EXISTS ' . $table);
        }
        $first->disconnect();
        $second->disconnect();
        unlink($database);
    }
})->with($omnibusFailureRaceDrivers)->with([false, true])->with([false, true]);
