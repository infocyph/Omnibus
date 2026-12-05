<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\RuntimeContext;

final class Worker
{
    private readonly RunwireBinding $runwire;

    private ?bool $previousAsyncSignals = null;

    /** @var array<int,callable|int> */
    private array $previousSignalHandlers = [];

    private bool $stopRequested = false;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly Consumer $consumer,
        private readonly WorkerOptions $options = new WorkerOptions(),
        private readonly ?WorkerLifecycle $lifecycle = null,
        ?RunwireBinding $runwire = null,
    ) {
        $this->runwire = $runwire ?? $consumer->runwireBinding();
    }

    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    /**
     * @throws \LogicException When host runtime ownership or state is invalid.
     * @throws \Infocyph\Runwire\Exception\CancelledException When the bound host operation is cancelled.
     * @throws \Throwable Propagated from a supplied callback, adapter or lifecycle operation.
     * @throws \InvalidArgumentException When the supplied configuration or input violates its bounds.
     * @throws \RuntimeException When required signal/process support is unavailable.
     */
    public function run(): void
    {
        $this->runLoop(null, true);
    }

    /**
     * @throws \LogicException When host runtime ownership or state is invalid.
     * @throws \Infocyph\Runwire\Exception\CancelledException When the bound host operation is cancelled.
     * @throws \Throwable Propagated from a supplied callback, adapter or lifecycle operation.
     * @throws \InvalidArgumentException When the supplied configuration or input violates its bounds.
     */
    public function runManaged(WorkerLifecycle $lifecycle): void
    {
        $this->runLoop($lifecycle, false);
    }

    public function runwireBinding(): RunwireBinding
    {
        return $this->runwire;
    }

    /**
     * @throws \LogicException When host runtime ownership or state is invalid.
     * @throws \Infocyph\Runwire\Exception\CancelledException When the bound host operation is cancelled.
     * @throws \Throwable Propagated from a supplied callback, adapter or lifecycle operation.
     */
    public function withRunwire(
        RuntimeContext $runtime,
        callable $callback,
        ?RequestContext $request = null,
        ?CoroutineScope $scope = null,
    ): mixed {
        return $this->runwire->withRunwire($runtime, $callback, $request, $scope);
    }

    /**
     * @throws \RuntimeException When required signal/process support is unavailable.
     */
    private function assertSignalSupport(): void
    {
        foreach (['pcntl_async_signals', 'pcntl_signal', 'pcntl_signal_get_handler'] as $function) {
            if (!function_exists($function)) {
                throw new \RuntimeException(
                    'Worker signal handling requires ext-pcntl. Install it or use WorkerOptions(handleSignals: false).',
                );
            }
        }
        foreach (['SIGINT', 'SIGTERM'] as $constant) {
            if (!defined($constant)) {
                throw new \RuntimeException(
                    'Worker signal handling requires ext-pcntl signal constants. Install ext-pcntl or disable signal handling.',
                );
            }
        }
    }

    private function externalStopRequested(?WorkerLifecycle $managedLifecycle): bool
    {
        return ($this->lifecycle?->stopRequested() ?? false)
            || ($managedLifecycle?->stopRequested() ?? false);
    }

    private function heartbeat(?WorkerLifecycle $managedLifecycle): void
    {
        $this->lifecycle?->heartbeat();
        if ($managedLifecycle !== null && $managedLifecycle !== $this->lifecycle) {
            $managedLifecycle->heartbeat();
        }
    }

    /**
     * @throws \Random\RandomException When the secure jitter source fails.
     */
    private function jittered(float $seconds): float
    {
        $ratio = $this->options->idleJitterRatio;
        if ($ratio === 0.0 || $seconds === 0.0) {
            return $seconds;
        }

        $spread = $seconds * $ratio;
        $random = (float) random_int(0, 1_000_000) / 1_000_000.0;

        return max(0.0, $seconds - $spread + (2.0 * $spread * $random));
    }

    /**
     * @throws \RuntimeException When required signal/process support is unavailable.
     */
    private function registerSignals(): void
    {
        if (!$this->options->handleSignals) {
            return;
        }

        $this->assertSignalSupport();
        foreach ([SIGTERM, SIGINT] as $signal) {
            $handler = pcntl_signal_get_handler($signal);
            $this->previousSignalHandlers[$signal] = is_callable($handler) ? $handler : match ($handler) {
                SIG_DFL => SIG_DFL,
                SIG_IGN => SIG_IGN,
                default => throw new \RuntimeException('Unable to restore an invalid previous signal handler.'),
            };
        }
        $this->previousAsyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function (): void {
            $this->stopRequested = true;
        });
        pcntl_signal(SIGINT, function (): void {
            $this->stopRequested = true;
        });
    }

    private function restoreSignals(): void
    {
        foreach ($this->previousSignalHandlers as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        $this->previousSignalHandlers = [];

        if ($this->previousAsyncSignals !== null) {
            pcntl_async_signals($this->previousAsyncSignals);
            $this->previousAsyncSignals = null;
        }
    }

    /**
     * @throws \LogicException When host runtime ownership or state is invalid.
     * @throws \Infocyph\Runwire\Exception\CancelledException When the bound host operation is cancelled.
     * @throws \Throwable Propagated from a supplied callback, adapter or lifecycle operation.
     * @throws \InvalidArgumentException When the supplied configuration or input violates its bounds.
     * @throws \RuntimeException When required signal/process support is unavailable.
     */
    private function runLoop(?WorkerLifecycle $managedLifecycle, bool $manageSignals): void
    {
        if ($manageSignals) {
            $this->registerSignals();
        }

        try {
            $startedAt = hrtime(true);
            $startedMemory = memory_get_usage(true);
            $processed = 0;
            $idleSleep = $this->options->idleSleepSeconds;
            $this->heartbeat($managedLifecycle);

            while (!$this->shouldStop($startedAt, $startedMemory, $processed, $managedLifecycle)) {
                $limit = $this->options->prefetch;
                if ($this->options->maxMessages !== null) {
                    $limit = min($limit, $this->options->maxMessages - $processed);
                }

                $result = $this->consumer->run(
                    $this->options->queue,
                    $limit,
                    $this->options->visibilitySeconds,
                );
                $processed += $result->received;
                $this->heartbeat($managedLifecycle);

                if ($this->externalStopRequested($managedLifecycle)) {
                    break;
                }

                if ($result->received > 0) {
                    $idleSleep = $this->options->idleSleepSeconds;

                    continue;
                }

                if ($idleSleep > 0.0) {
                    $this->runwire->sleep($this->jittered($idleSleep));
                    $idleSleep = min($this->options->maxIdleSleepSeconds, $idleSleep * 2.0);
                    $this->heartbeat($managedLifecycle);
                }
            }
        } finally {
            if ($manageSignals) {
                $this->restoreSignals();
            }
        }
    }

    private function shouldStop(
        int $startedAt,
        int $startedMemory,
        int $processed,
        ?WorkerLifecycle $managedLifecycle,
    ): bool {
        if ($this->stopRequested) {
            return true;
        }
        if ($this->externalStopRequested($managedLifecycle)) {
            return true;
        }
        if ($this->options->maxMessages !== null && $processed >= $this->options->maxMessages) {
            return true;
        }
        if (
            $this->options->maxRuntimeSeconds !== null
            && (hrtime(true) - $startedAt) / 1_000_000_000 >= $this->options->maxRuntimeSeconds
        ) {
            return true;
        }

        $currentMemory = memory_get_usage(true);
        if ($this->options->memoryLimitBytes !== null && $currentMemory >= $this->options->memoryLimitBytes) {
            return true;
        }

        return $this->options->maxMemoryGrowthBytes !== null
            && $currentMemory - $startedMemory >= $this->options->maxMemoryGrowthBytes;
    }
}
