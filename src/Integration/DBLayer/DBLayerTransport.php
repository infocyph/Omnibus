<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Integration\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Driver\Support\DriverProfile;
use Infocyph\DBLayer\Exceptions\TransactionException;
use Infocyph\Omnibus\Envelope\AttemptStamp;
use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\Omnibus\Serialization\DecodeFailure;
use Infocyph\Omnibus\Serialization\EnvelopeSerializer;
use Infocyph\Omnibus\Transport\InvalidReservation;
use Infocyph\Omnibus\Transport\QueueName;
use Infocyph\Omnibus\Transport\Reservation;
use Infocyph\Omnibus\Transport\ReservationReceipt;
use Infocyph\Omnibus\Transport\Transport;
use Infocyph\Omnibus\Workflow\AtomicWorkflowTransport;
use Infocyph\Omnibus\Workflow\WorkflowInconsistentDelivery;
use Infocyph\Omnibus\Workflow\WorkflowItem;
use Infocyph\Omnibus\Workflow\WorkflowItemStatus;
use Infocyph\Omnibus\Workflow\WorkflowNotFound;
use Infocyph\Omnibus\Workflow\WorkflowStore;
use Infocyph\Omnibus\Workflow\WorkflowTransition;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\UID\ULID;
use Psr\Clock\ClockInterface;

final readonly class DBLayerTransport implements AtomicWorkflowTransport, Transport
{
    private const int SETTLEMENT_ATTEMPTS = 3;

    private const int SETTLEMENT_BACKOFF_US = 100_000;

    private const int SETTLEMENT_JITTER_US = 50_000;

    private string $table;

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     */
    public function __construct(
        private Connection $connection,
        private EnvelopeSerializer $serializer,
        private ClockInterface $clock,
        string $table = 'omnibus_messages',
        ?RunwireBinding $runwire = null,
    ) {
        $this->table = SqlIdentifier::quote($table, $connection->getDriverName());
        $runwire?->registerConnection($connection);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    #[\Override]
    public function acknowledge(Reservation $reservation): void
    {
        $this->retryMutation(fn(): null => $this->deleteReservation($reservation, $this->connection));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     * @throws WorkflowNotFound When the workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When workflow settlement conflicts with its recorded state.
     */
    #[\Override]
    public function acknowledgeWorkflow(
        Reservation $reservation,
        WorkflowStore $store,
    ): WorkflowTransition {
        if (!$store instanceof DBLayerWorkflowStore || !$store->usesConnection($this->connection)) {
            throw new \LogicException('Atomic workflow settlement requires the same DBLayer connection.');
        }

        $identity = WorkflowItem::identity($reservation->envelope());
        if ($identity === null) {
            throw new \LogicException('Atomic workflow settlement requires a workflow stamp.');
        }

        try {
            return $this->transaction(
                fn(Connection $connection): WorkflowTransition => $this->settleWorkflow(
                    $reservation,
                    $store,
                    $identity,
                    $connection,
                ),
            );
        } catch (TransactionException $failure) {
            $this->rethrowWorkflowSettlementCause($failure);

            throw $failure;
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Exception When generating a message or reservation identifier fails.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     * @throws \UnexpectedValueException When stored queue data is malformed.
     */
    #[\Override]
    public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
    {
        self::validateReceive($queue, $limit, $visibilitySeconds);
        $effectiveLimit = $this->connection->safeBatchSize(
            parametersPerRow: 1,
            fixedBindings: 2,
            requested: $limit,
        );
        $now = $this->microseconds();
        $reservedUntil = Time::add($now, $visibilitySeconds);
        $token = ULID::generateMonotonic();

        /** @var list<array{id:mixed,message_id:mixed,payload:mixed,attempts:mixed}> $rows */
        $rows = $this->transaction(function (Connection $connection) use (
            $queue,
            $effectiveLimit,
            $now,
            $reservedUntil,
            $token,
        ): array {
            $rows = $this->selectReservableRows($connection, $queue, $effectiveLimit, $now);
            if ($rows === []) {
                return [];
            }

            $ids = [];
            foreach ($rows as $row) {
                $ids[] = self::rowString($row, 'id');
            }
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $changed = $connection->update(
                "UPDATE {$this->table} SET attempts = attempts + 1, reserved_until = ?, receipt = ? WHERE id IN ({$placeholders})",
                [$reservedUntil, $token, ...$ids],
            );
            if ($changed !== count($rows)) {
                throw new \RuntimeException('Queue reservation changed an unexpected number of rows.');
            }

            return $rows;
        });

        $reservations = [];
        foreach ($rows as $row) {
            $reservations[] = $this->reservationFromRow($row, $queue, $token);
        }

        return $reservations;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    #[\Override]
    public function reject(Reservation $reservation): void
    {
        $this->acknowledge($reservation);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    #[\Override]
    public function release(Reservation $reservation, float $delaySeconds = 0.0): void
    {
        if (!is_finite($delaySeconds) || $delaySeconds < 0.0) {
            throw new \InvalidArgumentException('Release delay must be a finite non-negative number.');
        }
        [$id, $token] = $this->receipt($reservation);
        $changed = $this->retryMutation(fn(): int => $this->connection->update(
            "UPDATE {$this->table} SET available_at = ?, reserved_until = NULL, receipt = NULL WHERE id = ? AND queue_name = ? AND receipt = ?",
            [
                Time::add($this->microseconds(), $delaySeconds),
                $id,
                $reservation->queue,
                $token,
            ],
        ));
        $this->assertChanged($changed, $reservation);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws \Exception When generating a message or reservation identifier fails.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     */
    #[\Override]
    public function send(Envelope $envelope, string $queue): Envelope
    {
        QueueName::assert($queue);
        if (!$envelope->last(MessageIdStamp::class) instanceof MessageIdStamp) {
            $envelope = $envelope->with(new MessageIdStamp(ULID::generateMonotonic()));
        }
        $delay = $envelope->last(DelayStamp::class);
        $now = $this->microseconds();
        $this->connection->insert(
            "INSERT INTO {$this->table} (id, message_id, queue_name, payload, available_at, attempts, reserved_until, receipt, created_at) VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, ?)",
            [
                ULID::generateMonotonic(),
                $envelope->last(MessageIdStamp::class)->id
                    ?? throw new \LogicException('Queued envelopes must have a message ID.'),
                $queue,
                StoredPayload::encode($this->serializer->encode($envelope)),
                Time::add(
                    $now,
                    $delay instanceof DelayStamp ? $delay->seconds : 0.0,
                ),
                $now,
            ],
        );

        return $envelope;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     * @throws \UnexpectedValueException When stored queue data is malformed.
     */
    #[\Override]
    public function size(string $queue): int
    {
        QueueName::assert($queue);
        $now = $this->microseconds();
        $count = $this->connection->scalar(
            "SELECT COUNT(*) FROM {$this->table} WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?)",
            [$queue, $now, $now],
        );
        if (
            (!is_int($count) && !is_string($count))
            || filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        ) {
            throw new \UnexpectedValueException('Queue count must be an integer.');
        }

        return (int) $count;
    }

    #[\Override]
    public function supportsWorkflowStore(WorkflowStore $store): bool
    {
        return $store instanceof DBLayerWorkflowStore && $store->usesConnection($this->connection);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When stored queue data is malformed.
     */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (
            (!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        ) {
            throw new \UnexpectedValueException(sprintf('Queue row "%s" must be an integer.', $key));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When stored queue data is malformed.
     */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException(sprintf('Queue row "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     */
    private static function validateReceive(string $queue, int $limit, float $visibilitySeconds): void
    {
        QueueName::assert($queue);
        if ($limit < 1 || !is_finite($visibilitySeconds) || $visibilitySeconds <= 0.0) {
            throw new \InvalidArgumentException(
                'Receive requires a queue, positive limit, and positive visibility timeout.',
            );
        }
        if ($limit > 1_000) {
            throw new \InvalidArgumentException('Receive limit cannot exceed 1000.');
        }
    }

    /**
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    private function assertChanged(int $changed, Reservation $reservation): void
    {
        if ($changed !== 1) {
            throw new InvalidReservation(sprintf(
                'Reservation "%s" is no longer active.',
                $reservation->receipt,
            ));
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    private function deleteReservation(Reservation $reservation, Connection $connection): null
    {
        [$id, $token] = $this->receipt($reservation);
        $deleted = $connection->delete(
            "DELETE FROM {$this->table} WHERE id = ? AND queue_name = ? AND receipt = ?",
            [$id, $reservation->queue, $token],
        );
        $this->assertChanged($deleted, $reservation);

        return null;
    }

    /**
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     */
    private function microseconds(): int
    {
        return Time::fromDate($this->clock->now());
    }

    /**
     * @return array{string,string}
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     */
    private function receipt(Reservation $reservation): array
    {
        return ReservationReceipt::decode($reservation->receipt);
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When stored queue data is malformed.
     * @throws \InvalidArgumentException When queue, timing or identifier input is invalid.
     * @throws \JsonException
     * @throws CancelledException When the host cancels decoding.
     */
    private function reservationFromRow(array $row, string $queue, string $token): Reservation
    {
        $id = self::rowString($row, 'id');
        $storedPayload = self::rowString($row, 'payload');
        $messageId = self::rowString($row, 'message_id');
        $attempt = self::rowInt($row, 'attempts') + 1;
        $receipt = ReservationReceipt::encode($id, $token);

        try {
            $payload = StoredPayload::decode($storedPayload);
        } catch (\Throwable $failure) {
            return Reservation::undecodable(
                $receipt,
                $queue,
                DecodeFailure::fromThrowable($storedPayload, $failure),
                $attempt,
                $messageId,
            );
        }

        try {
            $envelope = $this->serializer
                ->decode($payload)
                ->with(new AttemptStamp($attempt));

            return Reservation::decoded($receipt, $queue, $envelope, $attempt, $messageId);
        } catch (\Throwable $failure) {
            if ($failure instanceof CancelledException) {
                throw $failure;
            }

            return Reservation::undecodable(
                $receipt,
                $queue,
                DecodeFailure::fromThrowable($payload, $failure),
                $attempt,
                $messageId,
            );
        }
    }

    /**
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     * @throws WorkflowNotFound When the workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When workflow settlement conflicts with its recorded state.
     */
    private function rethrowWorkflowSettlementCause(TransactionException $failure): void
    {
        $cause = $failure->getPrevious();
        if (
            $cause instanceof WorkflowInconsistentDelivery
            || $cause instanceof WorkflowNotFound
            || $cause instanceof InvalidReservation
        ) {
            throw $cause;
        }
    }

    /**
     * @template TResult
     * @param callable():TResult $operation
     * @return TResult
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     */
    private function retryMutation(callable $operation): mixed
    {
        $driver = $this->connection->getDriverName();

        // Receipt-guarded settlement changes are safe to replay: only the
        // currently active reservation can be deleted or released once.
        return $this->connection->withQueryRetryPolicy(
            function (\Throwable $failure, int $attempt, string $sql, array $bindings) use ($driver): bool {
                unset($sql, $bindings);
                if (
                    $attempt >= self::SETTLEMENT_ATTEMPTS
                    || !DriverProfile::causedByRetryableTransactionError($driver, $failure)
                ) {
                    return false;
                }

                $microseconds = self::SETTLEMENT_BACKOFF_US * $attempt
                    + random_int(0, self::SETTLEMENT_JITTER_US);
                $this->connection->cooperativeSleep($microseconds / 1_000_000);

                return true;
            },
            $operation,
        );
    }

    /**
     * @return list<array<string, mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     */
    private function selectReservableRows(Connection $connection, string $queue, int $limit, int $now): array
    {
        $driver = $connection->getDriverName();
        $bindings = [$queue, $now, $now];

        $sql = match ($driver) {
            'mysql' => "SELECT id, message_id, payload, attempts FROM {$this->table} WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?) ORDER BY available_at, id LIMIT {$limit} FOR UPDATE SKIP LOCKED",
            'mariadb' => "SELECT id, message_id, payload, attempts FROM {$this->table} WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?) ORDER BY available_at, id LIMIT {$limit} FOR UPDATE SKIP LOCKED",
            'pgsql' => "SELECT id, message_id, payload, attempts FROM {$this->table} WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?) ORDER BY available_at, id LIMIT {$limit} FOR UPDATE SKIP LOCKED",
            'sqlite' => "SELECT id, message_id, payload, attempts FROM {$this->table} WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?) ORDER BY available_at, id LIMIT {$limit}",
            'mssql' => "SELECT TOP ({$limit}) id, message_id, payload, attempts FROM {$this->table} WITH (UPDLOCK, READPAST, ROWLOCK) WHERE queue_name = ? AND available_at <= ? AND (reserved_until IS NULL OR reserved_until <= ?) ORDER BY available_at, id",
            default => throw new \LogicException('Unsupported DBLayer queue driver.'),
        };

        return array_values($connection->select($sql, $bindings));
    }

    /**
     * @param array{kind:'batch'|'chain',workflow_id:string,item_id:string,index:int} $identity
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws InvalidReservation When the receipt is malformed or no longer owns the reservation.
     * @throws WorkflowNotFound When the workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When workflow settlement conflicts with its recorded state.
     */
    private function settleWorkflow(
        Reservation $reservation,
        DBLayerWorkflowStore $store,
        array $identity,
        Connection $connection,
    ): WorkflowTransition {
        if (
            $store->itemStatusForUpdate(
                $identity['workflow_id'],
                $identity['item_id'],
                $identity['index'],
            ) !== WorkflowItemStatus::Handled
        ) {
            throw new WorkflowInconsistentDelivery(
                'Atomic workflow settlement requires a handled item.',
            );
        }

        $this->deleteReservation($reservation, $connection);

        return $store->succeed(
            $identity['workflow_id'],
            $identity['item_id'],
            $identity['index'],
        );
    }

    /**
     * @template TResult
     * @param callable(Connection):TResult $operation
     * @return TResult
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or stored workflow state is inconsistent.
     * @throws \Throwable Propagated by the driver, serializer, runtime or caller-provided callbacks.
     */
    private function transaction(callable $operation): mixed
    {
        return $this->connection->transaction($operation, 3);
    }
}
