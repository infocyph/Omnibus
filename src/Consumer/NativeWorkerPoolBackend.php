<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

final class NativeWorkerPoolBackend implements WorkerPoolBackend
{
    private const int SUPERVISION_SLEEP_MICROSECONDS = 10_000;

    /** @var array<int,int> */
    private array $children = [];

    private bool $killEscalated = false;

    /** @var array<int,float> */
    private array $pendingRestarts = [];

    private ?bool $previousAsyncSignals = null;

    /** @var array<int,callable|int> */
    private array $previousSignalHandlers = [];

    private ?float $shutdownDeadline = null;

    private ?float $shutdownGraceSeconds = null;

    private bool $stopRequested = false;

    #[\Override]
    public function requestStop(): void
    {
        $this->stopRequested = true;
        $this->beginShutdown();
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     * @throws \Throwable Propagated from a caller callback or host lifecycle operation.
     */
    #[\Override]
    public function run(
        \Closure $workerFactory,
        int $concurrency,
        int $maximumRestarts,
        float $restartBackoffSeconds,
        float $shutdownGraceSeconds,
        ?WorkerLifecycle $lifecycle,
        float $lifecycleIntervalSeconds,
    ): void {
        if ($this->stopRequested) {
            return;
        }

        $this->assertProcessSupport();
        $this->shutdownGraceSeconds = $shutdownGraceSeconds;
        $failure = null;

        try {
            $this->registerSignals();
            try {
                $this->supervise(
                    $workerFactory,
                    $concurrency,
                    $maximumRestarts,
                    $restartBackoffSeconds,
                    $lifecycle,
                    $lifecycleIntervalSeconds,
                );
            } catch (\Throwable $error) {
                $failure = $error;
                $this->requestStop();
                $this->drainChildren();
            }
        } catch (\Throwable $error) {
            $failure ??= $error;
        } finally {
            try {
                $this->restoreSignals();
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
            $this->shutdownGraceSeconds = null;
            $this->pendingRestarts = [];
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function monotonicSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    /**
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     */
    private static function waitStatus(mixed $status): int
    {
        if (!is_int($status)) {
            throw new \UnexpectedValueException('pcntl_waitpid() returned an invalid child status.');
        }

        return $status;
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function assertProcessSupport(): void
    {
        foreach ([
            'pcntl_async_signals',
            'pcntl_fork',
            'pcntl_get_last_error',
            'pcntl_signal',
            'pcntl_signal_get_handler',
            'pcntl_sigprocmask',
            'pcntl_waitpid',
            'pcntl_wifexited',
            'pcntl_wifsignaled',
            'pcntl_wexitstatus',
            'pcntl_wtermsig',
            'posix_kill',
        ] as $function) {
            if (!function_exists($function)) {
                throw new \RuntimeException(
                    'The native WorkerPool backend requires ext-pcntl and ext-posix. Install them or choose a host-managed execution path.',
                );
            }
        }
        foreach ([
            'PCNTL_ECHILD',
            'PCNTL_EINTR',
            'SIG_DFL',
            'SIG_UNBLOCK',
            'SIGINT',
            'SIGKILL',
            'SIGTERM',
            'WNOHANG',
        ] as $constant) {
            if (!defined($constant)) {
                throw new \RuntimeException(
                    'The native WorkerPool backend requires ext-pcntl and ext-posix process constants.',
                );
            }
        }
    }

    private function beginShutdown(): void
    {
        $this->pendingRestarts = [];
        if ($this->children === [] || $this->shutdownGraceSeconds === null || $this->shutdownDeadline !== null) {
            return;
        }
        $this->shutdownDeadline = self::monotonicSeconds() + $this->shutdownGraceSeconds;

        $this->signalChildren(SIGTERM);
    }

    /**
     * @param array<int,int> $restarts
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function consumeChildExit(
        int $pid,
        ?int $status,
        array &$restarts,
        \Closure $workerFactory,
        int $maximumRestarts,
        float $restartBackoffSeconds,
    ): ?string {
        $slot = $this->children[$pid] ?? null;
        unset($this->children[$pid]);
        if ($slot === null || $this->stopRequested) {
            return null;
        }

        $cleanExit = $status !== null
            && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === 0;
        $cleanSignal = $status !== null
            && pcntl_wifsignaled($status)
            && pcntl_wtermsig($status) === SIGTERM;
        if ($cleanExit || $cleanSignal) {
            $restarts[$slot] = 0;
            $this->spawn($slot, $workerFactory);

            return null;
        }

        return $this->restartCrashedWorker(
            $slot,
            $restarts,
            $maximumRestarts,
            $restartBackoffSeconds,
        );
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     */
    private function drainChildren(): void
    {
        $this->beginShutdown();

        while ($this->children !== []) {
            if ($this->reapStoppedChild()) {
                continue;
            }

            $this->escalateShutdownIfNeeded();
            if ($this->children !== []) {
                usleep(self::SUPERVISION_SLEEP_MICROSECONDS);
            }
        }
    }

    /** @throws \RuntimeException When owned children cannot be reaped within the force-cleanup bound. */
    private function escalateShutdownIfNeeded(): void
    {
        if ($this->shutdownDeadline === null || self::monotonicSeconds() < $this->shutdownDeadline) {
            return;
        }
        if ($this->killEscalated) {
            throw new \RuntimeException('WorkerPool force-cleanup deadline expired with unreaped children.');
        }

        $this->killEscalated = true;
        $this->shutdownDeadline = self::monotonicSeconds() + 1.0;
        $this->signalChildren(SIGKILL);
    }

    /**
     * @return array{int,int|null}|null
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     */
    private function pollChild(): ?array
    {
        foreach (array_keys($this->children) as $pid) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid) {
                return [$pid, self::waitStatus($status)];
            }
            if ($waited === 0) {
                continue;
            }

            $error = pcntl_get_last_error();
            if ($error === PCNTL_EINTR) {
                continue;
            }
            if ($error === PCNTL_ECHILD) {
                return [$pid, null];
            }

            throw new \RuntimeException(sprintf(
                'Unable to wait for Omnibus worker process %d (pcntl error %d).',
                $pid,
                $error,
            ));
        }

        return null;
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     */
    private function reapStoppedChild(): bool
    {
        $child = $this->pollChild();
        if ($child === null) {
            return false;
        }

        unset($this->children[$child[0]]);

        return true;
    }

    /** @throws \RuntimeException When a previous signal handler is invalid. */
    private function registerSignals(): void
    {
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
        if (!pcntl_signal(SIGTERM, $this->stopFromSignal(...), false)
            || !pcntl_signal(SIGINT, $this->stopFromSignal(...), false)
        ) {
            throw new \RuntimeException('Unable to install WorkerPool signal handlers.');
        }
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function resetSignalsForChild(): void
    {
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_async_signals(false);
        if (!pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM, SIGINT])) {
            throw new \RuntimeException('Unable to unblock Omnibus worker child signals.');
        }
    }

    /** @param array<int,int> $restarts */
    private function restartCrashedWorker(
        int $slot,
        array &$restarts,
        int $maximumRestarts,
        float $restartBackoffSeconds,
    ): ?string {
        if ($restarts[$slot] >= $maximumRestarts) {
            return sprintf('Worker slot %d exhausted its restart budget.', $slot);
        }

        $restarts[$slot]++;
        $this->pendingRestarts[$slot] = self::monotonicSeconds()
            + $restartBackoffSeconds * (float) $restarts[$slot];

        return null;
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function restartDueWorkers(\Closure $workerFactory): void
    {
        foreach ($this->pendingRestarts as $slot => $deadline) {
            if ($this->stopRequested) {
                return;
            }
            if (self::monotonicSeconds() >= $deadline) {
                unset($this->pendingRestarts[$slot]);
                $this->spawn($slot, $workerFactory);
            }
        }
    }

    /** @throws \RuntimeException When a previous signal handler cannot be restored. */
    private function restoreSignals(): void
    {
        $failed = false;
        foreach ($this->previousSignalHandlers as $signal => $handler) {
            if (!pcntl_signal($signal, $handler)) {
                $failed = true;
            }
        }
        $this->previousSignalHandlers = [];

        if ($this->previousAsyncSignals !== null) {
            pcntl_async_signals($this->previousAsyncSignals);
            $this->previousAsyncSignals = null;
        }
        if ($failed) {
            throw new \RuntimeException('Unable to restore WorkerPool signal handlers.');
        }
    }

    private function serviceLifecycle(
        ?WorkerLifecycle $lifecycle,
        float $intervalSeconds,
        float &$nextAt,
    ): void {
        if ($lifecycle === null) {
            return;
        }

        $now = self::monotonicSeconds();
        if ($now < $nextAt) {
            return;
        }

        $nextAt = $now + $intervalSeconds;
        $lifecycle->heartbeat();
        if ($lifecycle->stopRequested()) {
            $this->requestStop();
        }
    }

    private function signalChildren(int $signal): void
    {
        foreach (array_keys($this->children) as $pid) {
            $status = 0;
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid || ($waited === -1 && pcntl_get_last_error() === PCNTL_ECHILD)) {
                unset($this->children[$pid]);

                continue;
            }
            if ($waited === 0) {
                posix_kill($pid, $signal);
            }
        }
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function spawn(int $slot, \Closure $workerFactory): void
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Unable to fork Omnibus worker process.');
        }
        if ($pid > 0) {
            $this->children[$pid] = $slot;
            if ($this->stopRequested) {
                posix_kill($pid, SIGTERM);
            }

            return;
        }

        try {
            $this->resetSignalsForChild();
            $worker = null;
            $stopping = false;
            $stop = static function () use (&$worker, &$stopping): void {
                $stopping = true;
                $worker?->requestStop();
            };
            if (!pcntl_signal(SIGTERM, $stop) || !pcntl_signal(SIGINT, $stop)) {
                throw new \RuntimeException('Unable to install worker child signal handlers.');
            }
            pcntl_async_signals(true);
            $worker = $workerFactory($slot);
            if ($stopping) {
                $worker->requestStop();
            }
            $worker->run();
            // Terminate without invoking shutdown callbacks inherited from the parent.
            if (!pcntl_signal(SIGTERM, SIG_DFL)) {
                throw new \RuntimeException('Unable to restore the worker termination signal.');
            }
            $this->terminateChild(SIGTERM);
        } catch (\Throwable) {
            $this->terminateChild(SIGKILL);
        }
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function spawnInitialWorkers(int $concurrency, \Closure $workerFactory): void
    {
        for ($slot = 0; $slot < $concurrency && !$this->stopRequested; $slot++) {
            $this->spawn($slot, $workerFactory);
        }
    }

    private function stopFromSignal(): void
    {
        $this->stopRequested = true;
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     * @throws \Throwable Propagated from a caller callback or host lifecycle operation.
     */
    private function supervise(
        \Closure $workerFactory,
        int $concurrency,
        int $maximumRestarts,
        float $restartBackoffSeconds,
        ?WorkerLifecycle $lifecycle,
        float $lifecycleIntervalSeconds,
    ): void {
        /** @var array<int,int> $restarts */
        $restarts = array_fill(0, $concurrency, 0);
        $nextLifecycleAt = self::monotonicSeconds();
        $this->serviceLifecycle($lifecycle, $lifecycleIntervalSeconds, $nextLifecycleAt);
        if ($this->stopRequested) {
            return;
        }

        $this->spawnInitialWorkers($concurrency, $workerFactory);
        $fatal = null;
        while ($this->children !== [] || $this->pendingRestarts !== []) {
            $cycleFailure = $this->supervisionCycle(
                $restarts,
                $workerFactory,
                $maximumRestarts,
                $restartBackoffSeconds,
                $lifecycle,
                $lifecycleIntervalSeconds,
                $nextLifecycleAt,
            );
            $fatal ??= $cycleFailure;
        }

        if ($fatal !== null) {
            throw new \RuntimeException($fatal);
        }
    }

    /**
     * @param array<int,int> $restarts
     * @param \Closure(int):Worker $workerFactory
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \UnexpectedValueException When the process wait returns invalid status.
     * @throws \Throwable Propagated from a caller callback or host lifecycle operation.
     */
    private function supervisionCycle(
        array &$restarts,
        \Closure $workerFactory,
        int $maximumRestarts,
        float $restartBackoffSeconds,
        ?WorkerLifecycle $lifecycle,
        float $lifecycleIntervalSeconds,
        float &$nextLifecycleAt,
    ): ?string {
        if (!$this->stopRequested) {
            $this->serviceLifecycle($lifecycle, $lifecycleIntervalSeconds, $nextLifecycleAt);
        }
        if ($this->stopRequested) {
            $this->drainChildren();

            return null;
        }

        $this->restartDueWorkers($workerFactory);
        $child = $this->children === [] ? null : $this->pollChild();
        if ($child === null) {
            usleep(self::SUPERVISION_SLEEP_MICROSECONDS);

            return null;
        }

        $fatal = $this->consumeChildExit(
            $child[0],
            $child[1],
            $restarts,
            $workerFactory,
            $maximumRestarts,
            $restartBackoffSeconds,
        );
        if ($fatal !== null) {
            $this->requestStop();
        }

        return $fatal;
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function terminateChild(int $signal): never
    {
        $pid = getmypid();
        if (!is_int($pid) || !posix_kill($pid, $signal)) {
            throw new \RuntimeException('Unable to terminate Omnibus worker child process.');
        }

        while (true) {
            usleep(self::SUPERVISION_SLEEP_MICROSECONDS);
        }
    }
}
