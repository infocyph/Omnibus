<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

final readonly class WorkerPool
{
    private WorkerPoolBackend $backend;

    /** @var \Closure(int):Worker */
    private \Closure $workerFactory;

    /**
     * The factory is invoked in each child after process creation. Create
     * database, Redis, broker and other process-bound resources inside it.
     *
     * @param callable(int):Worker $workerFactory
     * @throws \InvalidArgumentException When the supplied configuration or input violates its bounds.
     */
    public function __construct(
        callable $workerFactory,
        private int $concurrency = 1,
        private int $maximumRestarts = 5,
        private float $restartBackoffSeconds = 0.25,
        private float $shutdownGraceSeconds = 30.0,
        ?WorkerPoolBackend $backend = null,
        private ?WorkerLifecycle $lifecycle = null,
        private float $lifecycleIntervalSeconds = 1.0,
    ) {
        if ($concurrency < 1 || $concurrency > 256) {
            throw new \InvalidArgumentException('Worker concurrency must be between 1 and 256.');
        }
        if ($maximumRestarts < 0) {
            throw new \InvalidArgumentException('Worker maximum restarts must be non-negative.');
        }
        if (!is_finite($restartBackoffSeconds) || $restartBackoffSeconds < 0.0) {
            throw new \InvalidArgumentException('Worker restart backoff must be finite and non-negative.');
        }
        if (!is_finite($restartBackoffSeconds * (float) max(1, $maximumRestarts))) {
            throw new \InvalidArgumentException('Worker maximum restart backoff must be finite.');
        }
        if (!is_finite($shutdownGraceSeconds) || $shutdownGraceSeconds <= 0.0) {
            throw new \InvalidArgumentException('Worker shutdown grace must be positive and finite.');
        }
        if (!is_finite($lifecycleIntervalSeconds) || $lifecycleIntervalSeconds <= 0.0) {
            throw new \InvalidArgumentException('Worker lifecycle interval must be positive and finite.');
        }

        $this->workerFactory = $workerFactory(...);
        $this->backend = $backend ?? new NativeWorkerPoolBackend();
    }

    public function requestStop(): void
    {
        $this->backend->requestStop();
    }

    /**
     * @throws \Throwable Propagated from a supplied callback, adapter or lifecycle operation.
     */
    public function run(): void
    {
        $this->backend->run(
            $this->workerFactory,
            $this->concurrency,
            $this->maximumRestarts,
            $this->restartBackoffSeconds,
            $this->shutdownGraceSeconds,
            $this->lifecycle,
            $this->lifecycleIntervalSeconds,
        );
    }
}
