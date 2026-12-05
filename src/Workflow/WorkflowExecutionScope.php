<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

use Infocyph\Omnibus\Consumer\ExecutionScope;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;

final readonly class WorkflowExecutionScope implements ExecutionScope
{
    public function __construct(
        private ExecutionScope $inner,
        private WorkflowStore $workflows,
    ) {}

    /**
     * @throws WorkflowInconsistentDelivery
     * @throws WorkflowDispatchUnconfirmed
     */
    #[\Override]
    public function run(Envelope $envelope, callable $handler): mixed
    {
        $identity = WorkflowItem::identity($envelope);
        if ($identity === null) {
            return $this->inner->run($envelope, $handler);
        }

        $status = $this->workflows->itemStatus(
            $identity['workflow_id'],
            $identity['item_id'],
            $identity['index'],
        );
        if ($status === WorkflowItemStatus::Dispatched) {
            $result = $this->inner->run($envelope, $handler);
            $this->workflows->markHandled(
                $identity['workflow_id'],
                $identity['item_id'],
                $identity['index'],
            );

            return $result;
        }

        if (in_array($status, [
            WorkflowItemStatus::Handled,
            WorkflowItemStatus::Succeeded,
            WorkflowItemStatus::Failed,
            WorkflowItemStatus::Cancelled,
        ], true)) {
            return null;
        }

        $messageId = $envelope->last(MessageIdStamp::class);
        $item = $messageId === null ? null : $this->workflows->findItemByMessageId($messageId->id);
        if ($item === null
            || $item->workflowId !== $identity['workflow_id']
            || $item->itemId !== $identity['item_id']
            || $item->index !== $identity['index']) {
            throw new WorkflowInconsistentDelivery('Unconfirmed delivery does not match a stored workflow item.');
        }

        throw new WorkflowDispatchUnconfirmed(sprintf(
            'Workflow item "%s:%d" is awaiting dispatch confirmation.',
            $identity['workflow_id'],
            $identity['index'],
        ));
    }
}
