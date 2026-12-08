<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Consumer;

use Infocyph\Runwire\Exception\SupervisorException;
use Infocyph\Runwire\Loop\SelectLoop;
use Infocyph\Runwire\Supervisor\Enum\RestartBackoffMode;
use Infocyph\Runwire\Supervisor\Enum\RestartBudgetMode;
use Infocyph\Runwire\Supervisor\Enum\SupervisorEventType;
use Infocyph\Runwire\Supervisor\Enum\WorkerExitReason;
use Infocyph\Runwire\Supervisor\RestartPolicy;
use Infocyph\Runwire\Supervisor\Supervisor;
use Infocyph\Runwire\Supervisor\SupervisorEvent;
use Infocyph\Runwire\Supervisor\WorkerContext;
use Infocyph\Runwire\Supervisor\WorkerGroup;
use Infocyph\Runwire\Supervisor\WorkerRecyclePolicy;

final class RunwireWorkerPoolBackend implements WorkerPoolBackend
{
    private bool $stopRequested = false;

    private ?Supervisor $supervisor = null;

    #[\Override]
    public function requestStop(): void
    {
        $this->stopRequested = true;
        $this->supervisor?->stop();
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \InvalidArgumentException When the supplied timing or worker configuration is invalid.
     * @throws \OverflowException When Runwire cannot allocate another loop identifier.
     * @throws \LogicException When runtime ownership or lifecycle state is inconsistent.
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \Infocyph\Runwire\Exception\ListenerException When a supervisor listener fails.
     * @throws SupervisorException When the supervisor rejects a worker group.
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

        $this->assertRunwireAvailable();
        if ($this->lifecycleRequestsStop($lifecycle) || $this->stopRequested) {
            return;
        }

        $loop = new SelectLoop();
        $supervisor = $this->createSupervisor(
            $loop,
            $workerFactory,
            $concurrency,
            $maximumRestarts,
            $restartBackoffSeconds,
            $shutdownGraceSeconds,
        );
        $lifecycleFailure = null;
        $timer = null;
        $this->supervisor = $supervisor;

        try {
            $timer = $this->registerLifecycleTimer(
                $loop,
                $supervisor,
                $lifecycle,
                $lifecycleIntervalSeconds,
                $lifecycleFailure,
            );
            $supervisor->run();
        } catch (\Throwable $failure) {
            if ($lifecycleFailure !== null) {
                throw $lifecycleFailure;
            }

            $this->throwFailure($failure);
        } finally {
            if ($timer !== null) {
                $loop->cancel($timer);
            }
            $this->supervisor = null;
        }

        if ($lifecycleFailure !== null) {
            throw $lifecycleFailure;
        }
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     */
    private function assertRunwireAvailable(): void
    {
        foreach ([Supervisor::class, WorkerContext::class, WorkerGroup::class] as $class) {
            if (!class_exists($class)) {
                throw new \RuntimeException(
                    'The Runwire WorkerPool backend requires infocyph/runwire 4.1.1 or later within the supported 4.x line.',
                );
            }
        }
        if (!enum_exists(RestartBudgetMode::class) || !enum_exists(RestartBackoffMode::class)) {
            throw new \RuntimeException(
                'The Runwire WorkerPool backend requires infocyph/runwire 4.1.1 or later within the supported 4.x line.',
            );
        }
        foreach (['pcntl_fork', 'pcntl_waitpid', 'posix_kill'] as $function) {
            if (!function_exists($function)) {
                throw new \RuntimeException(
                    'The standalone Runwire WorkerPool backend requires ext-pcntl and ext-posix process support.',
                );
            }
        }
    }

    /**
     * @param \Closure(int):Worker $workerFactory
     * @throws \LogicException When runtime ownership or lifecycle state is inconsistent.
     * @throws \InvalidArgumentException When the supplied timing or worker configuration is invalid.
     * @throws SupervisorException When the supervisor rejects a worker group.
     */
    private function createSupervisor(
        SelectLoop $loop,
        \Closure $workerFactory,
        int $concurrency,
        int $maximumRestarts,
        float $restartBackoffSeconds,
        float $shutdownGraceSeconds,
    ): Supervisor {
        $supervisor = new Supervisor($loop);
        $supervisor->group(WorkerGroup::callbacks(
            name: 'omnibus',
            count: $concurrency,
            factory: static function (WorkerContext $context) use ($workerFactory): void {
                $worker = $workerFactory($context->slot);
                $context->ready();
                $worker->runManaged(new RunwireWorkerLifecycle($context));
                if (!$context->stopping()) {
                    $context->requestRecycle();
                }
            },
            restartPolicy: new RestartPolicy(
                maxRestarts: $maximumRestarts,
                initialBackoffSeconds: $restartBackoffSeconds,
                maxBackoffSeconds: $restartBackoffSeconds * (float) max(1, $maximumRestarts),
                budgetMode: RestartBudgetMode::SLOT_CONSECUTIVE,
                backoffMode: RestartBackoffMode::LINEAR,
            ),
            recyclePolicy: new WorkerRecyclePolicy(
                gracefulTimeoutSeconds: $shutdownGraceSeconds,
            ),
            automaticReady: false,
            readyTimeoutSeconds: max(10.0, $shutdownGraceSeconds),
            shutdownTimeoutSeconds: $shutdownGraceSeconds,
            reloadable: false,
        ));

        return $supervisor;
    }

    /**
     * @throws \Throwable Propagated from a caller callback or host lifecycle operation.
     */
    private function lifecycleRequestsStop(?WorkerLifecycle $lifecycle): bool
    {
        if ($lifecycle === null) {
            return false;
        }

        $lifecycle->heartbeat();
        if (!$lifecycle->stopRequested()) {
            return false;
        }

        $this->stopRequested = true;

        return true;
    }

    /**
     * @throws \InvalidArgumentException When the supplied timing or worker configuration is invalid.
     * @throws \OverflowException When Runwire cannot allocate another loop identifier.
     */
    private function registerLifecycleTimer(
        SelectLoop $loop,
        Supervisor $supervisor,
        ?WorkerLifecycle $lifecycle,
        float $lifecycleIntervalSeconds,
        ?\Throwable &$lifecycleFailure,
    ): ?int {
        if ($lifecycle === null) {
            return null;
        }

        $timer = $loop->repeat(
            $lifecycleIntervalSeconds,
            function () use ($lifecycle, $supervisor, &$lifecycleFailure): void {
                try {
                    if ($this->stopRequested || $this->lifecycleRequestsStop($lifecycle)) {
                        $this->requestStop();
                    }
                } catch (\Throwable $failure) {
                    $lifecycleFailure ??= $failure;
                    $supervisor->stop();
                }
            },
        );
        $supervisor->onEvent(static function (SupervisorEvent $event) use ($loop, $timer): void {
            if ($event->type === SupervisorEventType::SUPERVISOR_STOPPING) {
                $loop->cancel($timer);
            }
        });

        return $timer;
    }

    /**
     * @throws \RuntimeException When process support or worker supervision fails.
     * @throws \Throwable Propagated from a caller callback or host lifecycle operation.
     */
    private function throwFailure(\Throwable $supervisorFailure): never
    {
        if (!$supervisorFailure instanceof SupervisorException) {
            throw $supervisorFailure;
        }
        if ($supervisorFailure->reason === WorkerExitReason::RESTART_BUDGET_EXHAUSTED) {
            throw new \RuntimeException(
                'WorkerPool exhausted its restart budget.',
                previous: $supervisorFailure,
            );
        }

        throw new \RuntimeException(
            'Runwire WorkerPool supervision failed: ' . $supervisorFailure->getMessage(),
            previous: $supervisorFailure,
        );
    }
}
