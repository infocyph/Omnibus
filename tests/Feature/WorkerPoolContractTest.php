<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Feature;

use DateTimeImmutable;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\NativeWorkerLifecycle;
use Infocyph\Omnibus\Consumer\NativeWorkerPoolBackend;
use Infocyph\Omnibus\Consumer\RunwireWorkerPoolBackend;
use Infocyph\Omnibus\Consumer\Worker;
use Infocyph\Omnibus\Consumer\WorkerOptions;
use Infocyph\Omnibus\Consumer\WorkerPool;
use Infocyph\Omnibus\Consumer\WorkerPoolBackend;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Failure\InMemoryFailureStore;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\RecordingWorkerLifecycle;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

function omnibusMatrixBackend(string $name): WorkerPoolBackend
{
    return match ($name) {
        'native' => new NativeWorkerPoolBackend(),
        'runwire' => new RunwireWorkerPoolBackend(),
        default => throw new InvalidArgumentException('Unknown WorkerPool test backend.'),
    };
}

function omnibusAssertNoWorkerChildren(): void
{
    $status = 0;
    $pid = pcntl_waitpid(-1, $status, WNOHANG);

    expect($pid)->toBe(-1)
        ->and(pcntl_get_last_error())->toBe(PCNTL_ECHILD);
}

test('worker pool backends create and execute workers in the child process', function (string $backend): void {
    $report = tempnam(sys_get_temp_dir(), 'omnibus-pool-matrix-');
    if ($report === false) {
        throw new RuntimeException('Unable to allocate a WorkerPool matrix report.');
    }
    unlink($report);
    $parentPid = getmypid();
    if (!is_int($parentPid)) {
        throw new RuntimeException('Unable to resolve the parent PID.');
    }

    try {
        $lifecycle = new RecordingWorkerLifecycle(
            onStopRequested: static function () use ($report): bool {
                if (!is_file($report)) {
                    return false;
                }

                return str_contains((string) file_get_contents($report), 'handled:');
            },
        );
        $pool = new WorkerPool(
            static function () use ($report): Worker {
                $factoryPid = getmypid();
                if (!is_int($factoryPid)) {
                    throw new RuntimeException('Unable to resolve the worker-factory PID.');
                }
                file_put_contents($report, 'factory:' . $factoryPid . PHP_EOL, FILE_APPEND | LOCK_EX);

                $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
                $transport = new InMemoryTransport($clock);
                $transport->send(new Envelope(new TestCommand('matrix')), 'work');

                return new Worker(
                    new Consumer(
                        $transport,
                        new HandlerInvoker(new HandlerMap([
                            TestCommand::class => static function () use ($report): void {
                                $handlerPid = getmypid();
                                if (!is_int($handlerPid)) {
                                    throw new RuntimeException('Unable to resolve the handler PID.');
                                }
                                file_put_contents(
                                    $report,
                                    'handled:' . $handlerPid . PHP_EOL,
                                    FILE_APPEND | LOCK_EX,
                                );
                            },
                        ])),
                        new ExponentialRetryStrategy(),
                        new InMemoryFailureStore(),
                        $clock,
                    ),
                    new WorkerOptions(
                        queue: 'work',
                        idleSleepSeconds: 0.001,
                        maxIdleSleepSeconds: 0.001,
                        handleSignals: false,
                    ),
                );
            },
            backend: omnibusMatrixBackend($backend),
            lifecycle: $lifecycle,
            lifecycleIntervalSeconds: 0.01,
            shutdownGraceSeconds: 0.2,
        );

        $pool->run();

        $lines = file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException('Unable to read the WorkerPool matrix report.');
        }
        $factory = array_values(array_filter(
            $lines,
            static fn(string $line): bool => str_starts_with($line, 'factory:'),
        ));
        $handled = array_values(array_filter(
            $lines,
            static fn(string $line): bool => str_starts_with($line, 'handled:'),
        ));
        $factoryPid = isset($factory[0]) ? (int) substr($factory[0], strlen('factory:')) : 0;
        $handlerPid = isset($handled[0]) ? (int) substr($handled[0], strlen('handled:')) : 0;

        expect($factoryPid)->toBeGreaterThan(0)
            ->and($handlerPid)->toBe($factoryPid)
            ->and($factoryPid)->not->toBe($parentPid);

        omnibusAssertNoWorkerChildren();
    } finally {
        if (is_file($report)) {
            unlink($report);
        }
    }
})->with(['native', 'runwire']);

test('worker pool backends reap crashed children before propagating exhaustion', function (string $backend): void {
    $pool = new WorkerPool(
        static function (): Worker {
            throw new RuntimeException('matrix-crash');
        },
        maximumRestarts: 0,
        restartBackoffSeconds: 0,
        shutdownGraceSeconds: 0.1,
        backend: omnibusMatrixBackend($backend),
    );

    expect(fn() => $pool->run())
        ->toThrow(RuntimeException::class, 'exhausted its restart budget');
    omnibusAssertNoWorkerChildren();
})->with(['native', 'runwire']);

test('worker pool backends service lifecycle and cancel crash restarts during backoff', function (
    string $backend,
    int $concurrency,
    bool $failLifecycle,
): void {
    $report = tempnam(sys_get_temp_dir(), 'omnibus-backoff-');
    if ($report === false) {
        throw new RuntimeException('Unable to allocate backoff report.');
    }
    $started = hrtime(true);
    $beats = [];
    $lifecycle = new RecordingWorkerLifecycle(
        onHeartbeat: static function () use (&$beats): void {
            $beats[] = hrtime(true);
        },
        onStopRequested: static function () use ($started, $failLifecycle): bool {
            if ((hrtime(true) - $started) / 1_000_000_000 < 0.2) {
                return false;
            }
            if ($failLifecycle) {
                throw new RuntimeException('backoff lifecycle failure');
            }

            return true;
        },
    );
    try {
        $pool = new WorkerPool(
            static function (int $slot) use ($report): never {
                file_put_contents($report, $slot . PHP_EOL, FILE_APPEND | LOCK_EX);
                if ($slot === 0) {
                    throw new RuntimeException('backoff crash');
                }
                pcntl_signal(SIGTERM, SIG_IGN);
                $deadline = microtime(true) + 10.0;
                while (microtime(true) < $deadline) {
                    usleep(1_000);
                }
                throw new RuntimeException('Stubborn worker was not stopped by its supervisor.');
            },
            concurrency: $concurrency,
            maximumRestarts: 2,
            restartBackoffSeconds: 1.0,
            shutdownGraceSeconds: 0.05,
            backend: omnibusMatrixBackend($backend),
            lifecycle: $lifecycle,
            lifecycleIntervalSeconds: 0.01,
        );
        if ($failLifecycle) {
            expect(fn() => $pool->run())->toThrow(RuntimeException::class, 'backoff lifecycle failure');
        } else {
            $pool->run();
        }
        expect((hrtime(true) - $started) / 1_000_000_000)->toBeLessThan(0.8)
            ->and(count($beats))->toBeGreaterThan(5)
            ->and(file($report, FILE_IGNORE_NEW_LINES))->toHaveCount($concurrency);
        for ($index = 1; $index < count($beats); $index++) {
            expect(($beats[$index] - $beats[$index - 1]) / 1_000_000_000)->toBeLessThan(0.3);
        }
        omnibusAssertNoWorkerChildren();
    } finally {
        unlink($report);
    }
})->with(['native', 'runwire'])->with([1, 2])->with([false, true]);

test('worker pool backends restart pending slots and exhaust the crash budget', function (string $backend): void {
    $report = tempnam(sys_get_temp_dir(), 'omnibus-restarts-');
    if ($report === false) {
        throw new RuntimeException('Unable to allocate restart report.');
    }
    try {
        $pool = new WorkerPool(
            static function () use ($report): never {
                file_put_contents($report, 'crash' . PHP_EOL, FILE_APPEND | LOCK_EX);
                throw new RuntimeException('scheduled crash');
            },
            maximumRestarts: 2,
            restartBackoffSeconds: 0.02,
            shutdownGraceSeconds: 0.1,
            backend: omnibusMatrixBackend($backend),
        );
        expect(fn() => $pool->run())->toThrow(RuntimeException::class, 'exhausted its restart budget');
        expect(file($report))->toHaveCount(3);
        omnibusAssertNoWorkerChildren();
    } finally {
        unlink($report);
    }
})->with(['native', 'runwire']);


test('worker pool leaves unrelated child status owned by the host', function (string $backend): void {
    $externalPid = pcntl_fork();
    if ($externalPid === -1) {
        throw new RuntimeException('Unable to fork unrelated host child.');
    }
    if ($externalPid === 0) {
        usleep(20_000);
        $pid = getmypid();
        if (!is_int($pid) || !posix_kill($pid, SIGKILL)) {
            throw new RuntimeException('Unable to terminate unrelated host child.');
        }
        usleep(10_000);
        throw new RuntimeException('Signalled child did not terminate.');
    }

    $checks = 0;
    try {
        $lifecycle = new RecordingWorkerLifecycle(
            onStopRequested: static function () use (&$checks): bool {
                $checks++;

                return $checks >= 8;
            },
        );
        $pool = new WorkerPool(
            static function (): Worker {
                $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));

                return new Worker(
                    new Consumer(
                        new InMemoryTransport($clock),
                        new HandlerInvoker(new HandlerMap([])),
                        new ExponentialRetryStrategy(),
                        new InMemoryFailureStore(),
                        $clock,
                    ),
                    new WorkerOptions(
                        queue: 'work',
                        idleSleepSeconds: 0.001,
                        maxIdleSleepSeconds: 0.001,
                        handleSignals: false,
                    ),
                );
            },
            backend: omnibusMatrixBackend($backend),
            lifecycle: $lifecycle,
            lifecycleIntervalSeconds: 0.01,
            shutdownGraceSeconds: 0.2,
        );

        $pool->run();

        $status = 0;
        $waited = pcntl_waitpid($externalPid, $status);
        $status = \Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment::waitStatus($status);
        expect($waited)->toBe($externalPid)
            ->and(pcntl_wifsignaled($status))->toBeTrue()
            ->and(pcntl_wtermsig($status))->toBe(SIGKILL);

        omnibusAssertNoWorkerChildren();
    } finally {
        $status = 0;
        $waited = pcntl_waitpid($externalPid, $status, WNOHANG);
        if ($waited === 0) {
            posix_kill($externalPid, SIGKILL);
            pcntl_waitpid($externalPid, $status);
        }
    }
})->with(['native', 'runwire']);

test('native worker pool reaps concurrent owned crashes without touching foreign children', function (): void {
    $pool = new WorkerPool(
        static function (): Worker {
            throw new RuntimeException('concurrent owned crash');
        },
        concurrency: 2,
        maximumRestarts: 0,
        restartBackoffSeconds: 0,
        shutdownGraceSeconds: 0.1,
        backend: new NativeWorkerPoolBackend(),
    );

    expect(fn() => $pool->run())
        ->toThrow(RuntimeException::class, 'exhausted its restart budget');
    omnibusAssertNoWorkerChildren();
});

test('native fork defers a pending stop until the child owns its signal handlers', function (): void {
    $backend = new NativeWorkerPoolBackend();
    $fork = new ReflectionMethod($backend, 'forkWorker');
    $parentSignals = new NativeWorkerLifecycle();
    $previousMask = [];
    if (!pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM, SIGINT], $previousMask)) {
        throw new RuntimeException('Unable to capture the original signal mask.');
    }
    /** @phpstan-var list<int> $previousMask */

    try {
        $parentSignals->install(static function (): void {});
        $pid = $fork->invoke($backend, 0);
        if (!is_int($pid)) {
            throw new RuntimeException('Unable to resolve the fork fixture PID.');
        }
        if ($pid === 0) {
            $lifecycle = new NativeWorkerLifecycle();
            $self = getmypid();
            pcntl_async_signals(true);
            if (is_int($self) && posix_kill($self, SIGTERM)) {
                $lifecycle->prepareChild();
                $lifecycle->prepareCleanExit();
                posix_kill($self, $lifecycle->stopRequested() ? SIGTERM : SIGKILL);
            }

            throw new RuntimeException('Signal did not terminate the fork fixture.');
        }

        $mask = [];
        $restored = pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM, SIGINT], $mask);
        $status = 0;
        $waited = pcntl_waitpid($pid, $status);
        $status = \Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment::waitStatus($status);
        expect($restored)->toBeTrue()
            ->and($mask)->not->toContain(SIGTERM)
            ->and($mask)->not->toContain(SIGINT)
            ->and($waited)->toBe($pid)
            ->and(pcntl_wifsignaled($status))->toBeTrue()
            ->and(pcntl_wtermsig($status))->toBe(SIGTERM);
    } finally {
        pcntl_sigprocmask(SIG_SETMASK, $previousMask);
        $parentSignals->restore();
    }
});


test('native worker pool forgets only the owned pid already consumed from the kernel table', function (): void {
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Unable to fork missing-owned-child fixture.');
    }
    if ($pid === 0) {
        $self = getmypid();
        if (!is_int($self) || !posix_kill($self, SIGKILL)) {
            throw new RuntimeException('Unable to terminate missing-owned-child fixture.');
        }
        usleep(10_000);
        throw new RuntimeException('Signalled child did not terminate.');
    }

    $status = 0;
    expect(pcntl_waitpid($pid, $status))->toBe($pid);

    $backend = new NativeWorkerPoolBackend();
    $children = new ReflectionProperty($backend, 'children');
    $reap = new ReflectionMethod($backend, 'reapStoppedChild');
    $otherPid = $pid + 1_000_000;
    $children->setValue($backend, [$pid => 0, $otherPid => 1]);

    expect($reap->invoke($backend))->toBeTrue()
        ->and($children->getValue($backend))->toBe([$otherPid => 1]);
});

/** @throws \InvalidArgumentException */
function omnibusMatrixIdleWorker(?float $maxRuntimeSeconds = null): Worker
{
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));

    return new Worker(
        new Consumer(
            new InMemoryTransport($clock),
            new HandlerInvoker(new HandlerMap([])),
            new ExponentialRetryStrategy(),
            new InMemoryFailureStore(),
            $clock,
        ),
        new WorkerOptions(
            idleSleepSeconds: 0.001,
            maxIdleSleepSeconds: 0.001,
            maxRuntimeSeconds: $maxRuntimeSeconds,
        ),
    );
}

test('worker pool crash budgets are independent for each stable slot', function (string $backend): void {
    $report = tempnam(sys_get_temp_dir(), 'omnibus-slot-budget-');
    if ($report === false) {
        throw new RuntimeException('Unable to allocate slot budget report.');
    }
    $started = hrtime(true);
    try {
        $pool = new WorkerPool(
            static function (int $slot) use ($report): Worker {
                $line = (string) $slot;
                $previous = file($report, FILE_IGNORE_NEW_LINES);
                if (!is_array($previous)) {
                    throw new RuntimeException('Unable to read slot budget report.');
                }
                file_put_contents($report, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
                if (!in_array($line, $previous, true)) {
                    throw new RuntimeException('intentional first crash for slot');
                }

                return omnibusMatrixIdleWorker();
            },
            concurrency: 2,
            maximumRestarts: 1,
            restartBackoffSeconds: 0.01,
            shutdownGraceSeconds: 0.2,
            backend: omnibusMatrixBackend($backend),
            lifecycle: new RecordingWorkerLifecycle(
                onStopRequested: static function () use ($report, $started): bool {
                    $lines = file($report, FILE_IGNORE_NEW_LINES);
                    if (!is_array($lines)) {
                        throw new RuntimeException('Unable to read slot budget report.');
                    }
                    if ((hrtime(true) - $started) / 1_000_000_000 > 5.0) {
                        throw new RuntimeException('Timed out waiting for independent slot restarts.');
                    }

                    return count($lines) >= 4;
                },
            ),
            lifecycleIntervalSeconds: 0.01,
        );
        $pool->run();
        $lines = file($report, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            throw new RuntimeException('Unable to read final slot budget report.');
        }
        sort($lines);
        expect($lines)->toBe(['0', '0', '1', '1']);
        omnibusAssertNoWorkerChildren();
    } finally {
        unlink($report);
    }
})->with(['native', 'runwire']);

test('worker pool resets consecutive crashes after a clean worker cycle', function (string $backend): void {
    $report = tempnam(sys_get_temp_dir(), 'omnibus-reset-budget-');
    if ($report === false) {
        throw new RuntimeException('Unable to allocate reset budget report.');
    }
    $started = hrtime(true);
    try {
        $pool = new WorkerPool(
            static function () use ($report): Worker {
                $lines = file($report, FILE_IGNORE_NEW_LINES);
                if (!is_array($lines)) {
                    throw new RuntimeException('Unable to read reset budget report.');
                }
                $cycle = count($lines) + 1;
                file_put_contents($report, $cycle . PHP_EOL, FILE_APPEND | LOCK_EX);
                if ($cycle === 1 || $cycle === 3) {
                    throw new RuntimeException('intentional crash surrounding clean cycle');
                }

                return omnibusMatrixIdleWorker($cycle === 2 ? 0.02 : null);
            },
            maximumRestarts: 1,
            restartBackoffSeconds: 0.01,
            shutdownGraceSeconds: 0.2,
            backend: omnibusMatrixBackend($backend),
            lifecycle: new RecordingWorkerLifecycle(
                onStopRequested: static function () use ($report, $started): bool {
                    $lines = file($report, FILE_IGNORE_NEW_LINES);
                    if (!is_array($lines)) {
                        throw new RuntimeException('Unable to read reset budget report.');
                    }
                    if ((hrtime(true) - $started) / 1_000_000_000 > 5.0) {
                        throw new RuntimeException('Timed out waiting for clean-cycle budget reset.');
                    }

                    return count($lines) >= 4;
                },
            ),
            lifecycleIntervalSeconds: 0.01,
        );
        $pool->run();
        expect(file($report, FILE_IGNORE_NEW_LINES))->toBe(['1', '2', '3', '4']);
        omnibusAssertNoWorkerChildren();
    } finally {
        unlink($report);
    }
})->with(['native', 'runwire']);

test('worker pool rejects an overflowing derived restart backoff before spawning', function (): void {
    expect(fn () => new WorkerPool(
        static fn (): Worker => omnibusMatrixIdleWorker(),
        maximumRestarts: PHP_INT_MAX,
        restartBackoffSeconds: PHP_FLOAT_MAX,
    ))->toThrow(InvalidArgumentException::class, 'maximum restart backoff must be finite');
});
