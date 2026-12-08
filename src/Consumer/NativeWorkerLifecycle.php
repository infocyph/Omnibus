<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

/**
 * Owns native pool signal state and the child-local cooperative stop flag.
 *
 * @internal
 */
final class NativeWorkerLifecycle implements WorkerLifecycle
{
    private ?bool $previousAsyncSignals = null;

    /** @var array<int, int|string|callable> */
    private array $previousHandlers = [];

    private bool $stopping = false;

    #[\Override]
    public function heartbeat(): void {}

    /**
     * @param callable(): void $stop
     * @throws \RuntimeException When native signal setup fails.
     */
    public function install(callable $stop): void
    {
        foreach ([SIGTERM, SIGINT] as $signal) {
            $this->previousHandlers[$signal] = pcntl_signal_get_handler($signal);
        }
        $this->previousAsyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);
        if (!pcntl_signal(SIGTERM, $stop, false) || !pcntl_signal(SIGINT, $stop, false)) {
            throw new \RuntimeException('Unable to install WorkerPool signal handlers.');
        }
    }

    /** @throws \RuntimeException When child signal normalization fails. */
    public function prepareChild(): void
    {
        pcntl_async_signals(false);
        if (!pcntl_signal(SIGTERM, $this->requestStop(...)) || !pcntl_signal(SIGINT, $this->requestStop(...))) {
            throw new \RuntimeException('Unable to install worker child signal handlers.');
        }
        pcntl_async_signals(true);
        if (!pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM, SIGINT])) {
            throw new \RuntimeException('Unable to unblock Omnibus worker child signals.');
        }
        if (!pcntl_signal_dispatch()) {
            throw new \RuntimeException('Unable to dispatch pending Omnibus worker child signals.');
        }
    }

    /** @throws \RuntimeException When child termination signal setup fails. */
    public function prepareCleanExit(): void
    {
        if (!pcntl_signal(SIGTERM, SIG_DFL)) {
            throw new \RuntimeException('Unable to restore the worker termination signal.');
        }
    }

    public function requestStop(): void
    {
        $this->stopping = true;
    }

    /** @throws \RuntimeException When a previous signal handler cannot be restored. */
    public function restore(): void
    {
        $failed = false;
        foreach ($this->previousHandlers as $signal => $handler) {
            if (is_string($handler) && !is_callable($handler)) {
                $failed = true;

                continue;
            }

            /**
             * @phpstan-var int|callable $previous
             * @psalm-var int|callable():void|callable(int):void|callable(int, array<array-key, mixed>):void $previous
             */
            $previous = $handler;
            if (!pcntl_signal($signal, $previous)) {
                $failed = true;
            }
        }
        $this->previousHandlers = [];

        if ($this->previousAsyncSignals !== null) {
            pcntl_async_signals($this->previousAsyncSignals);
            $this->previousAsyncSignals = null;
        }
        if ($failed) {
            throw new \RuntimeException('Unable to restore WorkerPool signal handlers.');
        }
    }

    #[\Override]
    public function stopRequested(): bool
    {
        return $this->stopping;
    }
}
