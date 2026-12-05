<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Envelope;

final readonly class BatchStamp implements Stamp
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $workflowId,
        public string $itemId,
        public int $index,
    ) {
        if (
            preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $workflowId) !== 1
            || strlen($workflowId) > 26
            || preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $itemId) !== 1
            || strlen($itemId) > 26
            || $index < 0
        ) {
            throw new \InvalidArgumentException('Batch stamp requires workflow/item IDs and non-negative index.');
        }
    }
}
