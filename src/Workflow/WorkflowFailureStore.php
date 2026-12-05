<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureRetryClaim;
use Infocyph\Omnibus\Failure\FailureStore;

final readonly class WorkflowFailureStore implements FailureStore
{
    public function __construct(
        private FailureStore $inner,
        private WorkflowCoordinator $workflows,
    ) {}

    /**
     * @throws WorkflowInconsistentDelivery
     * @throws \Throwable
     */
    #[\Override]
    public function add(FailedMessage $failure): void
    {
        if ($failure->envelope !== null) {
            WorkflowItem::identity($failure->envelope);
        }
        $this->inner->add($failure);
        if ($failure->envelope !== null) {
            $this->workflows->fail($failure->envelope);

            return;
        }

        $this->workflows->failMessage($failure->id);
    }

    #[\Override]
    public function all(int $limit = 100): array
    {
        return $this->inner->all($limit);
    }

    #[\Override]
    public function claimRetry(string $id, float $leaseSeconds = 30.0): FailureRetryClaim
    {
        return $this->inner->claimRetry($id, $leaseSeconds);
    }

    #[\Override]
    public function clear(): int
    {
        return $this->inner->clear();
    }

    #[\Override]
    public function find(string $id): ?FailedMessage
    {
        return $this->inner->find($id);
    }

    #[\Override]
    public function markRetrySent(FailureRetryClaim $claim): bool
    {
        return $this->inner->markRetrySent($claim);
    }

    #[\Override]
    public function prune(\DateTimeImmutable $before): int
    {
        return $this->inner->prune($before);
    }

    #[\Override]
    public function releaseRetry(FailureRetryClaim $claim): bool
    {
        return $this->inner->releaseRetry($claim);
    }

    #[\Override]
    public function remove(string $id): bool
    {
        return $this->inner->remove($id);
    }

    #[\Override]
    public function removeRetried(FailureRetryClaim $claim): bool
    {
        return $this->inner->removeRetried($claim);
    }
}
