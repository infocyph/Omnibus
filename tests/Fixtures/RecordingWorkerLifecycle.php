<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Fixtures;

use Infocyph\Omnibus\Consumer\WorkerLifecycle;

final class RecordingWorkerLifecycle implements WorkerLifecycle
{
    public int $heartbeats = 0;

    public int $stopChecks = 0;

    private readonly ?\Closure $onHeartbeat;

    private readonly ?\Closure $onStopRequested;

    public function __construct(
        ?callable $onHeartbeat = null,
        ?callable $onStopRequested = null,
    ) {
        $this->onHeartbeat = $onHeartbeat === null ? null : $onHeartbeat(...);
        $this->onStopRequested = $onStopRequested === null ? null : $onStopRequested(...);
    }

    #[\Override]
    public function heartbeat(): void
    {
        $this->heartbeats++;
        if ($this->onHeartbeat !== null) {
            ($this->onHeartbeat)($this->heartbeats, $this);
        }
    }

    #[\Override]
    public function stopRequested(): bool
    {
        $this->stopChecks++;

        return $this->onStopRequested !== null && (bool) ($this->onStopRequested)($this->stopChecks, $this);
    }
}
