<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Integration\DBLayer;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Exceptions\TransactionException;
use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Envelope\BatchStamp;
use Infocyph\Omnibus\Envelope\ChainStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\Omnibus\Serialization\EnvelopeSerializer;
use Infocyph\Omnibus\Transport\QueueName;
use Infocyph\Omnibus\Workflow\WorkflowDispatchClaim;
use Infocyph\Omnibus\Workflow\WorkflowInconsistentDelivery;
use Infocyph\Omnibus\Workflow\WorkflowItem;
use Infocyph\Omnibus\Workflow\WorkflowItemStatus;
use Infocyph\Omnibus\Workflow\WorkflowNotFound;
use Infocyph\Omnibus\Workflow\WorkflowState;
use Infocyph\Omnibus\Workflow\WorkflowStatus;
use Infocyph\Omnibus\Workflow\WorkflowStore;
use Infocyph\Omnibus\Workflow\WorkflowTransition;
use Infocyph\UID\ULID;
use Psr\Clock\ClockInterface;

/**
 * Durable workflow state using DBLayer-owned transaction and locking semantics.
 */
final readonly class DBLayerWorkflowStore implements WorkflowStore
{
    private string $items;

    private string $workflows;

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    public function __construct(
        private Connection $connection,
        private EnvelopeSerializer $serializer,
        string $workflowTable = 'omnibus_workflows',
        private string $itemTable = 'omnibus_workflow_items',
        private ClockInterface $clock = new SystemClock(),
        ?RunwireBinding $runwire = null,
    ) {
        $driver = $connection->getDriverName();
        $runwire?->registerConnection($connection);
        $this->workflows = SqlIdentifier::quote($workflowTable, $driver);
        $this->items = SqlIdentifier::quote($this->itemTable, $driver);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws WorkflowInconsistentDelivery When a transition conflicts with the recorded item state.
     */
    #[\Override]
    public function cancel(string $id): WorkflowTransition
    {
        return $this->stateTransaction(function (Connection $connection) use ($id): WorkflowTransition {
            $before = $this->required($id, true);
            if (in_array($before->status, [WorkflowStatus::Completed, WorkflowStatus::Cancelled], true)) {
                return new WorkflowTransition($before);
            }

            $cancelled = $connection->update(
                "UPDATE {$this->items} SET item_status = 'cancelled', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_status IN ('pending', 'dispatching', 'dispatched')",
                [$id],
            );
            $cancelledNow = $before->status !== WorkflowStatus::Failed;
            $status = $cancelledNow ? 'cancelled' : 'failed';
            $connection->update(
                "UPDATE {$this->workflows} SET workflow_status = ?, cancelled = cancelled + ? WHERE id = ? AND workflow_status NOT IN ('completed', 'cancelled')",
                [$status, $cancelled, $id],
            );
            $state = $this->required($id);

            return new WorkflowTransition(
                $state,
                itemChanged: $cancelled > 0,
                cancelledNow: $cancelledNow,
                finalizedNow: $cancelled > 0 && self::isFinalized($state),
            );
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    #[\Override]
    public function claimPending(
        string $id,
        int $limit = 100,
        float $leaseSeconds = 30.0,
    ): array {
        self::validateClaim($limit, $leaseSeconds);

        try {
            $claims = $this->connection->transaction(
                fn(Connection $connection): array => $this->claimPendingWithinTransaction(
                    $connection,
                    $id,
                    $limit,
                    $leaseSeconds,
                ),
                3,
            );
        } catch (TransactionException $failure) {
            $cause = $failure->getPrevious();
            if ($cause instanceof WorkflowNotFound) {
                throw $cause;
            }

            throw $failure;
        }
        if (!is_array($claims) || !array_is_list($claims)) {
            throw new \LogicException('DBLayer returned invalid workflow claims.');
        }

        $resolved = [];
        foreach ($claims as $claim) {
            if (!$claim instanceof WorkflowDispatchClaim) {
                throw new \LogicException('DBLayer returned an invalid workflow claim.');
            }
            $resolved[] = $claim;
        }

        return $resolved;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     */
    #[\Override]
    public function confirmDispatched(string $id, string $itemId, string $claimToken): void
    {
        $confirmed = $this->connection->transaction(function (Connection $connection) use (
            $id,
            $itemId,
            $claimToken,
        ): bool {
            $changed = $connection->update(
                "UPDATE {$this->items} SET item_status = 'dispatched', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_id = ? AND item_status = 'dispatching' AND dispatch_claim_token = ?",
                [$id, $itemId, $claimToken],
            );
            if ($changed !== 1) {
                return false;
            }
            $connection->update(
                "UPDATE {$this->workflows} SET workflow_status = 'running' WHERE id = ? AND workflow_status = 'pending'",
                [$id],
            );

            return true;
        }, 3);
        if ($confirmed !== true) {
            throw new \LogicException(sprintf(
                'Workflow item "%s" has a stale dispatch claim.',
                $itemId,
            ));
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    #[\Override]
    public function createBatch(string $id, array $envelopes, string $queue): void
    {
        $this->create($id, 'batch', $envelopes, $queue);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    #[\Override]
    public function createChain(string $id, array $envelopes, string $queue): void
    {
        $this->create($id, 'chain', $envelopes, $queue);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws WorkflowInconsistentDelivery When a transition conflicts with the recorded item state.
     */
    #[\Override]
    public function fail(string $id, string $itemId, int $index): WorkflowTransition
    {
        return $this->stateTransaction(function (Connection $connection) use ($id, $itemId, $index): WorkflowTransition {
            $before = $this->required($id, true);
            if (in_array($before->status, [WorkflowStatus::Completed, WorkflowStatus::Cancelled], true)) {
                return new WorkflowTransition($before);
            }

            $failed = $connection->update(
                "UPDATE {$this->items} SET item_status = 'failed', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_id = ? AND item_index = ? AND item_status IN ('pending', 'dispatching', 'dispatched')",
                [$id, $itemId, $index],
            );
            if ($failed !== 1) {
                return new WorkflowTransition($before);
            }
            $cancelled = 0;
            if ($before->kind === 'chain') {
                $cancelled = $connection->update(
                    "UPDATE {$this->items} SET item_status = 'cancelled', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_index > ? AND item_status IN ('pending', 'dispatching', 'dispatched')",
                    [$id, $index],
                );
            }
            $failedNow = $before->status !== WorkflowStatus::Failed;
            $connection->update(
                "UPDATE {$this->workflows} SET workflow_status = 'failed', failed = failed + 1, cancelled = cancelled + ? WHERE id = ? AND workflow_status NOT IN ('completed', 'cancelled')",
                [$cancelled, $id],
            );
            $state = $this->required($id);

            return new WorkflowTransition(
                $state,
                itemChanged: true,
                failedNow: $failedNow,
                finalizedNow: self::isFinalized($state),
            );
        });
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    #[\Override]
    public function find(string $id): ?WorkflowState
    {
        $rows = $this->connection->select(
            "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WHERE id = ?",
            [$id],
        );

        return isset($rows[0]) ? $this->hydrateState($rows[0]) : null;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    #[\Override]
    public function findItemByMessageId(string $messageId): ?WorkflowItem
    {
        $rows = $this->writerSelect(
            "SELECT workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} WHERE message_id = ?",
            [$messageId],
        );

        return isset($rows[0]) ? $this->hydrateItem($rows[0]) : null;
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    #[\Override]
    public function itemStatus(string $id, string $itemId, int $index): WorkflowItemStatus
    {
        $rows = $this->writerSelect(
            "SELECT item_id, item_status FROM {$this->items} WHERE workflow_id = ? AND item_id = ? AND item_index = ?",
            [$id, $itemId, $index],
        );
        if (!isset($rows[0])) {
            throw new WorkflowNotFound(sprintf('Workflow item "%s:%d" was not found.', $id, $index));
        }

        return self::status($rows[0]);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    public function itemStatusForUpdate(string $id, string $itemId, int $index): WorkflowItemStatus
    {
        $sql = match ($this->connection->getDriverName()) {
            'mysql' => "SELECT item_status FROM {$this->items} WHERE workflow_id = ? AND item_id = ? AND item_index = ? FOR UPDATE",
            'mariadb' => "SELECT item_status FROM {$this->items} WHERE workflow_id = ? AND item_id = ? AND item_index = ? FOR UPDATE",
            'pgsql' => "SELECT item_status FROM {$this->items} WHERE workflow_id = ? AND item_id = ? AND item_index = ? FOR UPDATE",
            'sqlite' => "SELECT item_status FROM {$this->items} WHERE workflow_id = ? AND item_id = ? AND item_index = ?",
            'mssql' => "SELECT item_status FROM {$this->items} WITH (UPDLOCK, ROWLOCK) WHERE workflow_id = ? AND item_id = ? AND item_index = ?",
            default => throw new \LogicException('Unsupported DBLayer workflow driver.'),
        };
        $rows = $this->writerSelect($sql, [$id, $itemId, $index]);
        if (!isset($rows[0])) {
            throw new WorkflowNotFound(sprintf('Workflow item "%s:%d" was not found.', $id, $index));
        }

        return self::status($rows[0]);
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws WorkflowInconsistentDelivery When a transition conflicts with the recorded item state.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    #[\Override]
    public function markHandled(string $id, string $itemId, int $index): WorkflowItemStatus
    {
        $changed = $this->connection->update(
            "UPDATE {$this->items} SET item_status = 'handled', handled_at = ? WHERE workflow_id = ? AND item_id = ? AND item_index = ? AND item_status = 'dispatched'",
            [Time::fromDate($this->clock->now()), $id, $itemId, $index],
        );
        if ($changed === 1) {
            return WorkflowItemStatus::Handled;
        }
        $status = $this->itemStatus($id, $itemId, $index);
        if (in_array($status, [
            WorkflowItemStatus::Handled,
            WorkflowItemStatus::Succeeded,
            WorkflowItemStatus::Failed,
            WorkflowItemStatus::Cancelled,
        ], true)) {
            return $status;
        }

        throw new WorkflowInconsistentDelivery(sprintf(
            'Workflow item "%s:%d" could not transition from dispatched to handled.',
            $id,
            $index,
        ));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     */
    #[\Override]
    public function releaseDispatchClaim(string $id, string $itemId, string $claimToken): void
    {
        $changed = $this->connection->update(
            "UPDATE {$this->items} SET item_status = 'pending', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_id = ? AND item_status = 'dispatching' AND dispatch_claim_token = ?",
            [$id, $itemId, $claimToken],
        );
        if ($changed !== 1) {
            throw new \LogicException(sprintf(
                'Workflow item "%s" has a stale dispatch claim.',
                $itemId,
            ));
        }
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws WorkflowInconsistentDelivery When a transition conflicts with the recorded item state.
     */
    #[\Override]
    public function succeed(string $id, string $itemId, int $index): WorkflowTransition
    {
        return $this->stateTransaction(function (Connection $connection) use ($id, $itemId, $index): WorkflowTransition {
            $before = $this->required($id, true);
            $changed = $connection->update(
                "UPDATE {$this->items} SET item_status = 'succeeded' WHERE workflow_id = ? AND item_id = ? AND item_index = ? AND item_status = 'handled'",
                [$id, $itemId, $index],
            );
            if ($changed !== 1) {
                return new WorkflowTransition($before);
            }
            $connection->update(
                "UPDATE {$this->workflows} SET succeeded = succeeded + 1 WHERE id = ? AND succeeded + failed + cancelled < total",
                [$id],
            );
            $state = $this->required($id);
            $completedNow = $state->succeeded === $state->total
                && in_array($state->status, [WorkflowStatus::Pending, WorkflowStatus::Running], true);
            if ($completedNow) {
                $connection->update(
                    "UPDATE {$this->workflows} SET workflow_status = 'completed' WHERE id = ? AND workflow_status IN ('pending', 'running') AND succeeded = total",
                    [$id],
                );
                $state = $this->required($id);
            }

            return new WorkflowTransition(
                $state,
                itemChanged: true,
                completedNow: $completedNow,
                finalizedNow: self::isFinalized($state),
            );
        });
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    private static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (
            (!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false
        ) {
            throw new \UnexpectedValueException(sprintf('Workflow row "%s" must be an integer.', $key));
        }

        return (int) $value;
    }

    private static function isFinalized(WorkflowState $state): bool
    {
        return $state->succeeded + $state->failed + $state->cancelled === $state->total;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    private static function status(array $row): WorkflowItemStatus
    {
        return WorkflowItemStatus::tryFrom(self::string($row, 'item_status'))
            ?? throw new \UnexpectedValueException('Stored workflow item status is invalid.');
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException(sprintf('Workflow row "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    private static function validateClaim(int $limit, float $leaseSeconds): void
    {
        if ($limit < 1 || $limit > 1_000 || !is_finite($leaseSeconds) || $leaseSeconds <= 0.0) {
            throw new \InvalidArgumentException(
                'Workflow claim limit must be 1..1000 and its lease must be positive.',
            );
        }
    }

    /**
     * @return list<WorkflowDispatchClaim>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \Exception When generating the claim token fails.
     * @throws \RuntimeException When the claim update count differs from the selected rows.
     */
    private function claimPendingWithinTransaction(
        Connection $connection,
        string $id,
        int $limit,
        float $leaseSeconds,
    ): array {
        $state = $this->required($id, true);
        if (
            $state->status === WorkflowStatus::Cancelled
            || ($state->kind === 'chain' && $state->status === WorkflowStatus::Failed)
        ) {
            return [];
        }

        $now = Time::fromDate($this->clock->now());
        $connection->update(
            "UPDATE {$this->items} SET item_status = 'pending', dispatch_claim_token = NULL, dispatch_claim_until = NULL WHERE workflow_id = ? AND item_status = 'dispatching' AND dispatch_claim_until <= ?",
            [$id, $now],
        );
        $effectiveLimit = $connection->safeBatchSize(
            parametersPerRow: 1,
            fixedBindings: 3,
            requested: $limit,
        );
        $rows = $this->pendingClaimRows($connection, $id, $state->kind, $effectiveLimit);
        if ($rows === []) {
            return [];
        }

        $token = ULID::generateMonotonic();
        $expiresAt = Time::add($now, $leaseSeconds);
        $this->markRowsDispatching($connection, $id, $rows, $token, $expiresAt);

        return $this->hydrateClaims($rows, $token, $expiresAt);
    }

    /**
     * @param string $kind One of ``batch`` or ``chain``.
     * @param list<Envelope> $envelopes
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    private function create(string $id, string $kind, array $envelopes, string $queue): void
    {
        if ($kind !== 'batch' && $kind !== 'chain') {
            throw new \InvalidArgumentException('Workflow kind must be batch or chain.');
        }
        if (preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $id) !== 1 || strlen($id) > 26 || $envelopes === [] || count($envelopes) > 1_000) {
            throw new \InvalidArgumentException('Workflows require an ID and between 1 and 1000 messages.');
        }
        QueueName::assert($queue);
        $this->connection->transaction(function (Connection $connection) use (
            $id,
            $kind,
            $envelopes,
            $queue,
        ): void {
            $connection->insert(
                "INSERT INTO {$this->workflows} (id, kind, workflow_status, total, succeeded, failed, cancelled) VALUES (?, ?, 'pending', ?, 0, 0, 0)",
                [$id, $kind, count($envelopes)],
            );
            $chunkSize = $connection->safeBatchSize(parametersPerRow: 10, requested: 100);
            foreach (array_chunk($envelopes, $chunkSize, true) as $chunk) {
                $this->insertItems($connection, $this->itemRows($id, $kind, $queue, $chunk));
            }
        }, 3);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<WorkflowDispatchClaim>
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     */
    private function hydrateClaims(array $rows, string $token, int $expiresAt): array
    {
        $claims = [];
        foreach ($rows as $row) {
            $claims[] = new WorkflowDispatchClaim($this->hydrateItem($row), $token, $expiresAt);
        }

        return $claims;
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     */
    private function hydrateItem(array $row): WorkflowItem
    {
        $envelope = $this->serializer->decode(StoredPayload::decode(self::string($row, 'payload')));
        $messageId = $envelope->last(MessageIdStamp::class);
        if ($messageId === null || $messageId->id !== self::string($row, 'message_id')) {
            throw new \UnexpectedValueException('Stored workflow message identity does not match its payload.');
        }
        if ($envelope->last(BatchStamp::class) === null && $envelope->last(ChainStamp::class) === null) {
            throw new \UnexpectedValueException('Stored workflow payload has no workflow identity.');
        }

        return new WorkflowItem(
            self::string($row, 'workflow_id'),
            self::string($row, 'item_id'),
            self::int($row, 'item_index'),
            self::string($row, 'queue_name'),
            $envelope,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    private function hydrateState(array $row): WorkflowState
    {
        $status = WorkflowStatus::tryFrom(self::string($row, 'workflow_status'));
        if ($status === null) {
            throw new \UnexpectedValueException('Stored workflow status is invalid.');
        }

        return new WorkflowState(
            self::string($row, 'id'),
            self::string($row, 'kind'),
            $status,
            self::int($row, 'total'),
            self::int($row, 'succeeded'),
            self::int($row, 'failed'),
            self::int($row, 'cancelled'),
        );
    }

    /**
     * Use DBLayer's driver compiler for portable multi-row SQL, then its typed
     * raw insert path so PostgreSQL is not asked for an absent generated ID.
     *
     * @param list<array<string, mixed>> $rows
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \RuntimeException When DBLayer does not insert the items.
     */
    private function insertItems(Connection $connection, array $rows): void
    {
        $builder = $connection->table($this->itemTable);
        $compiled = $connection->getCompiler()->compile($builder->toInsertPayload($rows));
        if (!$connection->insert($compiled->sql, $compiled->bindings)) {
            throw new \RuntimeException('DBLayer did not insert workflow items.');
        }
    }

    /**
     * @param array<int, Envelope> $envelopes
     * @return list<array<string, mixed>>
     * @throws \Throwable Propagated by identifier generation or the caller-provided serializer.
     */
    private function itemRows(string $id, string $kind, string $queue, array $envelopes): array
    {
        $rows = [];
        foreach ($envelopes as $index => $envelope) {
            $itemId = ULID::generateMonotonic();
            $envelope = $envelope->without(ChainStamp::class, BatchStamp::class);
            $messageId = $envelope->last(MessageIdStamp::class);
            if ($messageId === null) {
                $messageId = new MessageIdStamp(ULID::generateMonotonic());
                $envelope = $envelope->with($messageId);
            }
            $stamp = $kind === 'chain'
                ? new ChainStamp($id, $itemId, $index)
                : new BatchStamp($id, $itemId, $index);
            $rows[] = [
                'workflow_id' => $id,
                'item_id' => $itemId,
                'message_id' => $messageId->id,
                'item_index' => $index,
                'queue_name' => $queue,
                'payload' => StoredPayload::encode($this->serializer->encode($envelope->with($stamp))),
                'item_status' => 'pending',
                'dispatch_claim_token' => null,
                'dispatch_claim_until' => null,
                'handled_at' => null,
            ];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \RuntimeException When the claim update count differs from the selected rows.
     */
    private function markRowsDispatching(
        Connection $connection,
        string $id,
        array $rows,
        string $token,
        int $expiresAt,
    ): void {
        $itemIds = [];
        foreach ($rows as $row) {
            $itemIds[] = self::string($row, 'item_id');
        }
        $placeholders = implode(', ', array_fill(0, count($itemIds), '?'));
        $changed = $connection->update(
            "UPDATE {$this->items} SET item_status = 'dispatching', dispatch_claim_token = ?, dispatch_claim_until = ? WHERE workflow_id = ? AND item_status = 'pending' AND item_id IN ({$placeholders})",
            [$token, $expiresAt, $id, ...$itemIds],
        );
        if ($changed !== count($rows)) {
            throw new \RuntimeException('Workflow dispatch claim changed an unexpected number of items.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     */
    private function pendingClaimRows(
        Connection $connection,
        string $id,
        string $kind,
        int $limit,
    ): array {
        $resolvedLimit = $kind === 'chain' ? 1 : $limit;
        $chainPredecessor = $kind === 'chain'
            ? " AND NOT EXISTS (SELECT 1 FROM {$this->items} AS earlier WHERE earlier.workflow_id = current_item.workflow_id AND earlier.item_index < current_item.item_index AND earlier.item_status <> 'succeeded')"
            : '';
        $sql = match ($connection->getDriverName()) {
            'mysql' => "SELECT workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} AS current_item WHERE workflow_id = ? AND item_status = 'pending'{$chainPredecessor} ORDER BY item_index LIMIT {$resolvedLimit} FOR UPDATE SKIP LOCKED",
            'mariadb' => "SELECT workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} AS current_item WHERE workflow_id = ? AND item_status = 'pending'{$chainPredecessor} ORDER BY item_index LIMIT {$resolvedLimit} FOR UPDATE SKIP LOCKED",
            'pgsql' => "SELECT workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} AS current_item WHERE workflow_id = ? AND item_status = 'pending'{$chainPredecessor} ORDER BY item_index LIMIT {$resolvedLimit} FOR UPDATE SKIP LOCKED",
            'sqlite' => "SELECT workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} AS current_item WHERE workflow_id = ? AND item_status = 'pending'{$chainPredecessor} ORDER BY item_index LIMIT {$resolvedLimit}",
            'mssql' => "SELECT TOP ({$resolvedLimit}) workflow_id, item_id, item_index, queue_name, message_id, payload FROM {$this->items} AS current_item WITH (UPDLOCK, READPAST, ROWLOCK) WHERE workflow_id = ? AND item_status = 'pending'{$chainPredecessor} ORDER BY item_index",
            default => throw new \LogicException('Unsupported DBLayer workflow driver.'),
        };

        return array_values($connection->select($sql, [$id]));
    }

    /**
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws \Infocyph\DBLayer\Exceptions\QueryException When a statement or binding limit is rejected.
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws \UnexpectedValueException When persisted workflow data is malformed.
     * @throws \InvalidArgumentException When workflow inputs or timestamps are outside their supported ranges.
     */
    private function required(string $id, bool $forUpdate = false): WorkflowState
    {
        if (!$forUpdate) {
            return $this->find($id)
                ?? throw new WorkflowNotFound(sprintf('Workflow "%s" was not found.', $id));
        }

        $sql = match ($this->connection->getDriverName()) {
            'mysql' => "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WHERE id = ? FOR UPDATE",
            'mariadb' => "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WHERE id = ? FOR UPDATE",
            'pgsql' => "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WHERE id = ? FOR UPDATE",
            'sqlite' => "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WHERE id = ?",
            'mssql' => "SELECT id, kind, workflow_status, total, succeeded, failed, cancelled FROM {$this->workflows} WITH (UPDLOCK, ROWLOCK) WHERE id = ?",
            default => throw new \LogicException('Unsupported DBLayer workflow driver.'),
        };
        $rows = $this->connection->select($sql, [$id]);

        return isset($rows[0])
            ? $this->hydrateState($rows[0])
            : throw new WorkflowNotFound(sprintf('Workflow "%s" was not found.', $id));
    }

    /**
     * @param callable(Connection):WorkflowTransition $operation
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     * @throws WorkflowNotFound When the requested workflow or item does not exist.
     * @throws WorkflowInconsistentDelivery When a transition conflicts with the recorded item state.
     */
    private function stateTransaction(callable $operation): WorkflowTransition
    {
        try {
            $transition = $this->connection->transaction($operation, 3);
        } catch (TransactionException $failure) {
            $cause = $failure->getPrevious();
            if ($cause instanceof WorkflowNotFound || $cause instanceof WorkflowInconsistentDelivery) {
                throw $cause;
            }

            throw $failure;
        }
        if (!$transition instanceof WorkflowTransition) {
            throw new \LogicException('DBLayer returned an invalid workflow transaction result.');
        }

        return $transition;
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return array<int, array<string, mixed>>
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity or configuration fails.
     * @throws TransactionException When transaction execution fails.
     * @throws \Infocyph\Runwire\Exception\CancelledException When a bound host operation is cancelled.
     * @throws \LogicException When the runtime or persisted workflow state is inconsistent.
     * @throws \Throwable Propagated by DBLayer, its driver or caller-provided codec/runtime callbacks.
     */
    private function writerSelect(string $sql, array $bindings): array
    {
        $rows = [];
        $this->connection->transaction(function (Connection $connection) use (
            $sql,
            $bindings,
            &$rows,
        ): void {
            $rows = $connection->select($sql, $bindings);
        }, 3);

        return $rows;
    }
}
