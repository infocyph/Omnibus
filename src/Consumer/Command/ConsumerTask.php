<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer\Command;

use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\ConsumerResult;

final readonly class ConsumerTask
{
    public function __construct(private Consumer $consumer) {}

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public function run(ConsumeRequest $request): ConsumerResult
    {
        return $this->consumer->run(
            $request->queue,
            $request->limit,
            $request->visibilitySeconds,
        );
    }
}
