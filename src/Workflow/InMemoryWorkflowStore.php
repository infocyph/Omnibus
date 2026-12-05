<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Envelope\BatchStamp;
use Infocyph\Omnibus\Envelope\ChainStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\Omnibus\Transport\QueueName;
use Infocyph\UID\ULID;
use Psr\Clock\ClockInterface;

final class InMemoryWorkflowStore implements WorkflowStore
{
    /** @var array<string, array{workflow_id:string,index:int}> */
    private array $messageIndex = [];

    /**
     * @var array<string, array{
     *     kind: 'batch'|'chain',
     *     status: WorkflowStatus,
     *     items: list<array{
     *         item: WorkflowItem,
     *         status: WorkflowItemStatus,
     *         claim_token: string|null,
     *         claim_until: int|null
     *     }>
     * }>
     */
    private array $workflows = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function cancel(string $id): WorkflowTransition
    {
        $workflow = &$this->workflow($id);
        if (in_array($workflow['status'], [WorkflowStatus::Completed, WorkflowStatus::Cancelled], true)) {
            return new WorkflowTransition($this->state($id, $workflow));
        }

        $cancelled = 0;
        foreach ($workflow['items'] as &$entry) {
            if (self::cancelActiveEntry($entry)) {
                $cancelled++;
            }
        }
        unset($entry);

        $cancelledNow = $workflow['status'] !== WorkflowStatus::Failed;
        if ($cancelledNow) {
            $workflow['status'] = WorkflowStatus::Cancelled;
        }
        $state = $this->state($id, $workflow);

        return new WorkflowTransition(
            $state,
            itemChanged: $cancelled > 0,
            cancelledNow: $cancelledNow,
            finalizedNow: $cancelled > 0 && self::isFinalized($state),
        );
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \Exception When identifier generation fails.
     */
    #[\Override]
    public function claimPending(
        string $id,
        int $limit = 100,
        float $leaseSeconds = 30.0,
    ): array {
        self::validateClaim($limit, $leaseSeconds);
        $workflow = &$this->workflow($id);
        if (
            $workflow['status'] === WorkflowStatus::Cancelled
            || ($workflow['kind'] === 'chain' && $workflow['status'] === WorkflowStatus::Failed)
        ) {
            return [];
        }

        $now = Time::fromDate($this->clock->now());
        $this->releaseExpiredClaims($id, $now);
        $expiresAt = Time::add($now, $leaseSeconds);

        return $workflow['kind'] === 'chain'
            ? $this->claimChainItem($id, $expiresAt)
            : $this->claimBatchItems($id, $limit, $expiresAt);
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws \LogicException When recorded state or claim ownership is inconsistent.
     */
    #[\Override]
    public function confirmDispatched(string $id, string $itemId, string $claimToken): void
    {
        $workflow = &$this->workflow($id);
        $entry = &$this->entry($workflow, $this->indexByItem($workflow, $itemId));
        if (
            $entry['status'] !== WorkflowItemStatus::Dispatching
            || $entry['claim_token'] !== $claimToken
        ) {
            throw new \LogicException(sprintf('Workflow item "%s" has a stale dispatch claim.', $itemId));
        }

        $entry['status'] = WorkflowItemStatus::Dispatched;
        $entry['claim_token'] = null;
        $entry['claim_until'] = null;
        if ($this->workflows[$id]['status'] === WorkflowStatus::Pending) {
            $this->workflows[$id]['status'] = WorkflowStatus::Running;
        }
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws \Exception When identifier generation fails.
     */
    #[\Override]
    public function createBatch(string $id, array $envelopes, string $queue): void
    {
        $this->create($id, 'batch', $envelopes, $queue);
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws \Exception When identifier generation fails.
     */
    #[\Override]
    public function createChain(string $id, array $envelopes, string $queue): void
    {
        $this->create($id, 'chain', $envelopes, $queue);
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When an item's identity or state conflicts with its delivery.
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function fail(string $id, string $itemId, int $index): WorkflowTransition
    {
        $workflow = &$this->workflow($id);
        if (in_array($workflow['status'], [WorkflowStatus::Completed, WorkflowStatus::Cancelled], true)) {
            return new WorkflowTransition($this->state($id, $workflow));
        }

        $entry = &$this->entry($workflow, $index);
        self::assertIdentity($entry, $itemId);
        if (!in_array($entry['status'], [
            WorkflowItemStatus::Pending,
            WorkflowItemStatus::Dispatching,
            WorkflowItemStatus::Dispatched,
        ], true)) {
            return new WorkflowTransition($this->state($id, $workflow));
        }
        $entry['status'] = WorkflowItemStatus::Failed;
        $entry['claim_token'] = null;
        $entry['claim_until'] = null;
        if ($workflow['kind'] === 'chain') {
            foreach ($workflow['items'] as &$candidate) {
                if ($candidate['item']->index > $index) {
                    self::cancelActiveEntry($candidate);
                }
            }
            unset($candidate);
        }
        $failedNow = $workflow['status'] !== WorkflowStatus::Failed;
        $workflow['status'] = WorkflowStatus::Failed;
        $state = $this->state($id, $workflow);

        return new WorkflowTransition(
            $state,
            itemChanged: true,
            failedNow: $failedNow,
            finalizedNow: self::isFinalized($state),
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function find(string $id): ?WorkflowState
    {
        $workflow = $this->workflows[$id] ?? null;

        return $workflow === null ? null : $this->state($id, $workflow);
    }

    /**
     * @throws \LogicException When recorded state or claim ownership is inconsistent.
     */
    #[\Override]
    public function findItemByMessageId(string $messageId): ?WorkflowItem
    {
        $location = $this->messageIndex[$messageId] ?? null;
        if ($location === null) {
            return null;
        }

        $entry = $this->workflows[$location['workflow_id']]['items'][$location['index']] ?? null;
        if ($entry === null) {
            throw new \LogicException('Workflow message index references a missing item.');
        }

        return $entry['item'];
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When an item's identity or state conflicts with its delivery.
     */
    #[\Override]
    public function itemStatus(string $id, string $itemId, int $index): WorkflowItemStatus
    {
        $entry = $this->entry($this->workflow($id), $index);
        self::assertIdentity($entry, $itemId);

        return $entry['status'];
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When an item's identity or state conflicts with its delivery.
     * @throws \LogicException When recorded state or claim ownership is inconsistent.
     */
    #[\Override]
    public function markHandled(string $id, string $itemId, int $index): WorkflowItemStatus
    {
        $workflow = &$this->workflow($id);
        $entry = &$this->entry($workflow, $index);
        self::assertIdentity($entry, $itemId);
        if ($entry['status'] === WorkflowItemStatus::Dispatched) {
            $entry['status'] = WorkflowItemStatus::Handled;

            return WorkflowItemStatus::Handled;
        }
        if (in_array($entry['status'], [
            WorkflowItemStatus::Handled,
            WorkflowItemStatus::Succeeded,
            WorkflowItemStatus::Failed,
            WorkflowItemStatus::Cancelled,
        ], true)) {
            return $entry['status'];
        }

        if (in_array($entry['status'], [WorkflowItemStatus::Pending, WorkflowItemStatus::Dispatching], true)) {
            throw new WorkflowInconsistentDelivery(sprintf(
                'Workflow item "%s:%d" cannot be marked handled while it is %s.',
                $id,
                $index,
                $entry['status']->value,
            ));
        }

        throw new \LogicException('Unhandled workflow item status.');
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws \LogicException When recorded state or claim ownership is inconsistent.
     */
    #[\Override]
    public function releaseDispatchClaim(string $id, string $itemId, string $claimToken): void
    {
        $workflow = &$this->workflow($id);
        $entry = &$this->entry($workflow, $this->indexByItem($workflow, $itemId));
        if (
            $entry['status'] !== WorkflowItemStatus::Dispatching
            || $entry['claim_token'] !== $claimToken
        ) {
            throw new \LogicException(sprintf('Workflow item "%s" has a stale dispatch claim.', $itemId));
        }
        $entry['status'] = WorkflowItemStatus::Pending;
        $entry['claim_token'] = null;
        $entry['claim_until'] = null;
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     * @throws WorkflowInconsistentDelivery When an item's identity or state conflicts with its delivery.
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function succeed(string $id, string $itemId, int $index): WorkflowTransition
    {
        $workflow = &$this->workflow($id);
        $entry = &$this->entry($workflow, $index);
        self::assertIdentity($entry, $itemId);
        if ($entry['status'] !== WorkflowItemStatus::Handled) {
            return new WorkflowTransition($this->state($id, $workflow));
        }

        $entry['status'] = WorkflowItemStatus::Succeeded;
        $state = $this->state($id, $workflow);
        $completedNow = $state->succeeded === $state->total
            && in_array($workflow['status'], [WorkflowStatus::Pending, WorkflowStatus::Running], true);
        if ($completedNow) {
            $workflow['status'] = WorkflowStatus::Completed;
            $state = $this->state($id, $workflow);
        }

        return new WorkflowTransition(
            $state,
            itemChanged: true,
            completedNow: $completedNow,
            finalizedNow: self::isFinalized($state),
        );
    }

    /**
     * @param array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null} $entry
     * @throws WorkflowInconsistentDelivery When an item's identity or state conflicts with its delivery.
     */
    private static function assertIdentity(array $entry, string $itemId): void
    {
        if ($entry['item']->itemId !== $itemId) {
            throw new WorkflowInconsistentDelivery('Workflow item identity does not match its index.');
        }
    }

    /** @param array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null} $entry */
    private static function cancelActiveEntry(array &$entry): bool
    {
        if (!in_array($entry['status'], [
            WorkflowItemStatus::Pending,
            WorkflowItemStatus::Dispatching,
            WorkflowItemStatus::Dispatched,
        ], true)) {
            return false;
        }

        $entry['status'] = WorkflowItemStatus::Cancelled;
        $entry['claim_token'] = null;
        $entry['claim_until'] = null;

        return true;
    }

    private static function isFinalized(WorkflowState $state): bool
    {
        return $state->succeeded + $state->failed + $state->cancelled === $state->total;
    }

    /**
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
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
     * @param array{
     *     kind: 'batch'|'chain',
     *     status: WorkflowStatus,
     *     items: list<array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null}>
     * } $workflow
     * @return array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null}
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     */
    private function &entry(array &$workflow, int $index): array
    {
        if (!isset($workflow['items'][$index])) {
            throw new \OutOfBoundsException(sprintf('Workflow index %d does not exist.', $index));
        }

        $entry = &$workflow['items'][$index];

        return $entry;
    }

    /**
     * @return array{
     *     kind: 'batch'|'chain',
     *     status: WorkflowStatus,
     *     items: list<array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null}>
     * }
     * @throws WorkflowNotFound When the requested workflow does not exist.
     */
    private function &workflow(string $id): array
    {
        if (!isset($this->workflows[$id])) {
            throw new WorkflowNotFound(sprintf('Workflow "%s" was not found.', $id));
        }

        $workflow = &$this->workflows[$id];

        return $workflow;
    }

    /**
     * @return list<WorkflowDispatchClaim>
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \Exception When identifier generation fails.
     */
    private function claimBatchItems(string $id, int $limit, int $expiresAt): array
    {
        $workflow = &$this->workflow($id);
        $claims = [];
        foreach ($workflow['items'] as &$entry) {
            if ($entry['status'] !== WorkflowItemStatus::Pending) {
                continue;
            }

            $claims[] = $this->claimEntry($entry, $expiresAt);
            if (count($claims) >= $limit) {
                break;
            }
        }
        unset($entry);

        return $claims;
    }

    /**
     * @return list<WorkflowDispatchClaim>
     * @throws WorkflowNotFound When the requested workflow does not exist.
     * @throws \Exception When identifier generation fails.
     */
    private function claimChainItem(string $id, int $expiresAt): array
    {
        $workflow = &$this->workflow($id);
        foreach ($workflow['items'] as &$entry) {
            if ($entry['status'] === WorkflowItemStatus::Succeeded) {
                continue;
            }
            if ($entry['status'] !== WorkflowItemStatus::Pending) {
                return [];
            }

            return [$this->claimEntry($entry, $expiresAt)];
        }

        return [];
    }

    /**
     * @param array{
     *     item: WorkflowItem,
     *     status: WorkflowItemStatus,
     *     claim_token: string|null,
     *     claim_until: int|null
     * } $entry
     * @throws \Exception When identifier generation fails.
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     */
    private function claimEntry(array &$entry, int $expiresAt): WorkflowDispatchClaim
    {
        $token = ULID::generateMonotonic();
        $entry['status'] = WorkflowItemStatus::Dispatching;
        $entry['claim_token'] = $token;
        $entry['claim_until'] = $expiresAt;

        return new WorkflowDispatchClaim($entry['item'], $token, $expiresAt);
    }

    /**
     * @param string $kind One of ``batch`` or ``chain``.
     * @param list<Envelope> $envelopes
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     * @throws \Exception When identifier generation fails.
     */
    private function create(string $id, string $kind, array $envelopes, string $queue): void
    {
        if ($kind !== 'batch' && $kind !== 'chain') {
            throw new \InvalidArgumentException('Workflow kind must be batch or chain.');
        }
        if (
            preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $id) !== 1
            || strlen($id) > 26
            || $envelopes === []
            || count($envelopes) > 1_000
            || isset($this->workflows[$id])
        ) {
            throw new \InvalidArgumentException('Workflows require a unique ID and between 1 and 1000 items.');
        }
        QueueName::assert($queue);
        $items = [];
        $messageIds = [];
        foreach ($envelopes as $index => $envelope) {
            $itemId = ULID::generateMonotonic();
            $envelope = $envelope->without(ChainStamp::class, BatchStamp::class);
            $messageId = $envelope->last(MessageIdStamp::class);
            if (!$messageId instanceof MessageIdStamp) {
                $messageId = new MessageIdStamp(ULID::generateMonotonic());
                $envelope = $envelope->with($messageId);
            }
            $this->recordMessageId($messageIds, $messageId->id, $index);
            $stamp = $kind === 'chain'
                ? new ChainStamp($id, $itemId, $index)
                : new BatchStamp($id, $itemId, $index);
            $items[] = [
                'item' => new WorkflowItem($id, $itemId, $index, $queue, $envelope->with($stamp)),
                'status' => WorkflowItemStatus::Pending,
                'claim_token' => null,
                'claim_until' => null,
            ];
        }

        $this->workflows[$id] = [
            'kind' => $kind,
            'status' => WorkflowStatus::Pending,
            'items' => $items,
        ];
        foreach ($messageIds as $messageId => $index) {
            $this->messageIndex[$messageId] = ['workflow_id' => $id, 'index' => $index];
        }
    }

    /**
     * @param array{
     *     kind: 'batch'|'chain',
     *     status: WorkflowStatus,
     *     items: list<array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null}>
     * } $workflow
     * @throws \OutOfBoundsException When the requested workflow item does not exist.
     */
    private function indexByItem(array $workflow, string $itemId): int
    {
        foreach ($workflow['items'] as $index => $entry) {
            if ($entry['item']->itemId === $itemId) {
                return $index;
            }
        }

        throw new \OutOfBoundsException(sprintf('Workflow item "%s" does not exist.', $itemId));
    }

    /**
     * @param array<string, int> $messageIds
     * @throws \InvalidArgumentException When input, configuration or timestamps violate supported bounds.
     */
    private function recordMessageId(array &$messageIds, string $messageId, int $index): void
    {
        if (isset($messageIds[$messageId]) || isset($this->messageIndex[$messageId])) {
            throw new \InvalidArgumentException('Workflow message IDs must be unique across retained workflows.');
        }

        $messageIds[$messageId] = $index;
    }

    /**
     * @throws WorkflowNotFound When the requested workflow does not exist.
     */
    private function releaseExpiredClaims(string $id, int $now): void
    {
        $workflow = &$this->workflow($id);
        foreach ($workflow['items'] as &$entry) {
            if (
                $entry['status'] === WorkflowItemStatus::Dispatching
                && $entry['claim_until'] !== null
                && $entry['claim_until'] <= $now
            ) {
                $entry['status'] = WorkflowItemStatus::Pending;
                $entry['claim_token'] = null;
                $entry['claim_until'] = null;
            }
        }
        unset($entry);
    }

    /**
     * @param array{
     *     kind: 'batch'|'chain',
     *     status: WorkflowStatus,
     *     items: list<array{item: WorkflowItem,status: WorkflowItemStatus,claim_token: string|null,claim_until: int|null}>
     * } $workflow
     * @throws \InvalidArgumentException
     */
    private function state(string $id, array $workflow): WorkflowState
    {
        $succeeded = $failed = $cancelled = 0;
        foreach ($workflow['items'] as $entry) {
            $succeeded += $entry['status'] === WorkflowItemStatus::Succeeded ? 1 : 0;
            $failed += $entry['status'] === WorkflowItemStatus::Failed ? 1 : 0;
            $cancelled += $entry['status'] === WorkflowItemStatus::Cancelled ? 1 : 0;
        }

        return new WorkflowState(
            $id,
            $workflow['kind'],
            $workflow['status'],
            count($workflow['items']),
            $succeeded,
            $failed,
            $cancelled,
        );
    }
}
