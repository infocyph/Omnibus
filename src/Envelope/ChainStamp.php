<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Envelope;

final readonly class ChainStamp implements Stamp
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
            $workflowId === ''
            || strlen($workflowId) > 26
            || $itemId === ''
            || strlen($itemId) > 26
            || $index < 0
        ) {
            throw new \InvalidArgumentException('Chain stamp requires workflow/item IDs and non-negative index.');
        }
    }
}
