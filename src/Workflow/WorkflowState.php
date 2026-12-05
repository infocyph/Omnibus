<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Workflow;

final readonly class WorkflowState
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $id,
        public string $kind,
        public WorkflowStatus $status,
        public int $total,
        public int $succeeded,
        public int $failed,
        public int $cancelled,
    ) {
        if (
            preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $id) !== 1
            || strlen($id) > 26
            || !in_array($kind, ['batch', 'chain'], true)
            || $total < 1
            || min($succeeded, $failed, $cancelled) < 0
            || $succeeded + $failed + $cancelled > $total
        ) {
            throw new \InvalidArgumentException('Workflow state counters are invalid.');
        }
    }
}
