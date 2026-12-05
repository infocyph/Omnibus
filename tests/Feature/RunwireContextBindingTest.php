<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Feature;

use DateTimeImmutable;
use DomainException;
use Fiber;
use Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext;
use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwireIntegration;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\Worker;
use Infocyph\Omnibus\Consumer\WorkerOptions;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Failure\InMemoryFailureStore;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\Sender;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Runwire\Coroutine\CoroutineRuntime;
use Infocyph\Runwire\Coroutine\CoroutineScope;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\Runtime\RequestExecutionPolicy;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use LogicException;
use RuntimeException;
use WeakMap;
use WeakReference;

/**
 * @throws \InvalidArgumentException
 */
function omnibusRunwireRuntime(int $generation = 1, bool $coroutines = false): RuntimeContext
{
    return RuntimeContext::fromCapabilities(
        new RuntimeCapabilities(
            RuntimeDriver::NATIVE,
            persistentProcess: true,
            persistentApplication: true,
            runwireLoopAvailable: $coroutines,
            supportsRunwireCoroutines: $coroutines,
        ),
        'omnibus-test',
        workerSlot: 0,
        generation: $generation,
        concurrent: $coroutines,
    );
}

test('Runwire binding forwards exact host identities and restores every borrowed owner', function (): void {
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime, requestId: 'omnibus-request-1');
    $binding = new RunwireBinding();
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $binding->registerConnection($connection);
    CacheRunwireIntegration::bind($runtime);

    $sender = new class($binding, $connection) implements Sender {
        /** @var array<string, mixed> */
        public array $observed = [];

        public function __construct(
            private RunwireBinding $binding,
            private Connection $connection,
        ) {}

        /**
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         */
        #[\Override]
        public function send(Envelope $envelope, string $queue): Envelope
        {
            unset($queue);
            $db = $this->connection->runwireBinding();
            $cache = CacheRunwireIntegration::current();
            $this->observed = [
                'runtime' => $this->binding->runtime(),
                'request' => $this->binding->request(),
                'db_runtime' => $db['runtime'] ?? null,
                'db_request' => $db['request'] ?? null,
                'cache_runtime' => $cache?->runtime,
                'cache_request' => $cache?->request,
            ];

            return $envelope;
        }
    };
    $bus = new MessageBus(
        new RouteMap(default: new Route('recording')),
        new TransportRegistry(['recording' => $sender]),
        $binding,
    );

    try {
        $bus->withRunwire(
            $runtime,
            fn(): Envelope => $bus->dispatch(new TestCommand('bound')),
            $request,
        );

        $observed = $sender->observed;
        expect($observed['runtime'])->toBe($runtime)
            ->and($observed['request'])->toBe($request)
            ->and($observed['db_runtime'])->toBe($runtime)
            ->and($observed['db_request'])->toBe($request)
            ->and($observed['cache_runtime'])->toBe($runtime)
            ->and($observed['cache_request'])->toBe($request)
            ->and($binding->runtime())->toBeNull()
            ->and($binding->request())->toBeNull()
            ->and($connection->runwireBinding())->toBeNull()
            ->and(CacheRunwireIntegration::current())->toBeNull();
    } finally {
        CacheRunwireIntegration::release($runtime);
    }
});

test('a binding does not retain collected host connections and remains usable afterwards', function (): void {
    $binding = new RunwireBinding();
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $reference = WeakReference::create($connection);
    $binding->registerConnection($connection);
    unset($connection);
    gc_collect_cycles();

    expect($reference->get())->toBeNull();
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime);
    try {
        expect($binding->withRunwire(
            $runtime,
            static fn(): mixed => $binding->run(static fn(): int => 42),
            $request,
        ))->toBe(42)
            ->and($binding->runtime())->toBeNull()
            ->and($binding->request())->toBeNull();
    } finally {
        $request->complete();
    }
});

test('late adapter registration in a bound callback still forwards nested dispatch ownership', function (): void {
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime, requestId: 'late-registration');
    $binding = new RunwireBinding();
    $connection = new Connection(ConnectionConfig::fromArray([
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]));
    $sender = new class($connection) implements Sender {
        /** @var array<string, mixed>|null */
        public ?array $observed = null;

        public function __construct(private Connection $connection) {}

        /**
         * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
         */
        #[\Override]
        public function send(Envelope $envelope, string $queue): Envelope
        {
            unset($queue);
            $this->observed = $this->connection->runwireBinding();

            return $envelope;
        }
    };
    $bus = new MessageBus(
        new RouteMap(default: new Route('recording')),
        new TransportRegistry(['recording' => $sender]),
        $binding,
    );

    $bus->withRunwire($runtime, function () use ($binding, $connection, $bus): void {
        $binding->registerConnection($connection);
        $bus->dispatch(new TestCommand('late-registration'));
    }, $request);

    $observed = $sender->observed;
    expect($observed['runtime'] ?? null)->toBe($runtime)
        ->and($observed['request'] ?? null)->toBe($request)
        ->and($connection->runwireBinding())->toBeNull()
        ->and($binding->runtime())->toBeNull();
});

test('a host can bind CacheLayer after entering Omnibus and forward the nested operation', function (): void {
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime);
    $sender = new class implements Sender {
        public ?RunwireExecutionContext $observed = null;

        #[\Override]
        public function send(Envelope $envelope, string $queue): Envelope
        {
            unset($queue);
            $this->observed = CacheRunwireIntegration::current();

            return $envelope;
        }
    };
    $bus = new MessageBus(
        new RouteMap(default: new Route('recording')),
        new TransportRegistry(['recording' => $sender]),
    );

    try {
        $bus->withRunwire($runtime, static function () use ($bus, $runtime): void {
            CacheRunwireIntegration::bind($runtime);
            $bus->dispatch(new TestCommand('late-cache-binding'));
        }, $request);

        $observed = $sender->observed;
        expect($observed?->runtime)->toBe($runtime)
            ->and($observed?->request)->toBe($request)
            ->and(CacheRunwireIntegration::current())->toBeNull()
            ->and(CacheRunwireIntegration::runtime())->toBe($runtime);
    } finally {
        CacheRunwireIntegration::release($runtime);
        $request->complete();
    }
});

test('cold binding does not autoload an unused optional CacheLayer integration', function (): void {
    $probe = <<<'PHP'
require $argv[1];
$runtime = Infocyph\Runwire\RuntimeContext::standalone();
$request = Infocyph\Runwire\RequestContext::create($runtime);
$binding = new Infocyph\Omnibus\Integration\Runwire\RunwireBinding();
$before = class_exists(Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::class, false);
$result = $binding->withRunwire($runtime, fn() => $binding->run(fn() => 42), $request);
$after = class_exists(Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::class, false);
$request->complete();
fwrite(STDOUT, json_encode([$before, $result, $after], JSON_THROW_ON_ERROR));
PHP;
    $process = proc_open(
        [PHP_BINARY, '-r', $probe, dirname(__DIR__, 2).'/vendor/autoload.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start the cold binding probe.');
    }
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0)
        ->and($errors)->toBe('')
        ->and($output)->toBe('[false,42,false]');
});

test('one Consumer can be reused across completed Runwire requests without retaining context', function (): void {
    $runtime = omnibusRunwireRuntime();
    $binding = new RunwireBinding();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $seen = [];
    $consumer = new Consumer(
        $transport,
        new HandlerInvoker(new HandlerMap([
            TestCommand::class => static function () use (&$seen, $binding): void {
                $seen[] = $binding->request()?->requestId;
            },
        ])),
        new ExponentialRetryStrategy(),
        new InMemoryFailureStore(),
        $clock,
        runwire: $binding,
    );

    foreach (['first', 'second'] as $requestId) {
        $request = RequestContext::create($runtime, requestId: $requestId);
        $transport->send(new Envelope(new TestCommand($requestId)), 'work');
        $consumer->withRunwire(
            $runtime,
            fn() => $consumer->run('work'),
            $request,
        );
        $request->complete();

        expect($binding->runtime())->toBeNull()
            ->and($binding->request())->toBeNull();
    }

    expect($seen)->toBe(['first', 'second']);
});

test('Runwire binding rejects invalid ownership, cancellation, and stale runtime generations', function (): void {
    $binding = new RunwireBinding();
    $runtime = omnibusRunwireRuntime(generation: 2);
    $other = omnibusRunwireRuntime(generation: 2);
    $request = RequestContext::create($runtime, requestId: 'valid');

    $binding->withRunwire($runtime, static fn(): null => null, $request);

    $wrongRequest = RequestContext::create($other, requestId: 'wrong-runtime');
    expect(fn() => $binding->withRunwire($runtime, static fn(): null => null, $wrongRequest))
        ->toThrow(LogicException::class, 'different runtime');

    $completed = RequestContext::create($runtime, requestId: 'completed');
    $completed->complete();
    expect(fn() => $binding->withRunwire($runtime, static fn(): null => null, $completed))
        ->toThrow(LogicException::class, 'Completed');

    $cancelled = RequestContext::create($runtime, requestId: 'cancelled');
    $cancelled->cancel(CancellationReason::HOST_CANCELLED);
    expect(fn() => $binding->withRunwire($runtime, static fn(): null => null, $cancelled))
        ->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);

    expect(fn() => $binding->withRunwire(
        omnibusRunwireRuntime(generation: 1),
        static fn(): null => null,
    ))->toThrow(LogicException::class, 'Stale');

    $wrongPid = new RuntimeContext(
        driver: $runtime->driver,
        mode: $runtime->mode,
        workerSlot: $runtime->workerSlot,
        generation: 3,
        pid: $runtime->pid + 1,
        persistent: $runtime->persistent,
        concurrent: $runtime->concurrent,
        ownsListener: $runtime->ownsListener,
        ownsEventLoop: $runtime->ownsEventLoop,
        ownsWorkerPool: $runtime->ownsWorkerPool,
        capabilities: $runtime->capabilities,
    );
    expect(fn() => $binding->withRunwire($wrongPid, static fn(): null => null))
        ->toThrow(LogicException::class, 'PID');
});

test('an already bound Fiber cannot resume with an obsolete Runwire generation', function (): void {
    $binding = new RunwireBinding();
    $first = omnibusRunwireRuntime(generation: 1);
    $newer = omnibusRunwireRuntime(generation: 2);
    $probe = new class {
        public bool $performedBusinessWork = false;
    };
    $fiber = new Fiber(function () use ($binding, $first, $probe): void {
        $binding->withRunwire($first, function () use ($binding, $probe): void {
            expect(Fiber::suspend())->toBeNull();
            $binding->run(static function () use ($probe): void {
                $probe->performedBusinessWork = true;
            });
        });
    });

    $fiber->start();
    expect($fiber->isSuspended())->toBeTrue();
    $binding->withRunwire($newer, static fn(): null => null);

    expect(fn(): mixed => $fiber->resume())->toThrow(LogicException::class, 'Stale')
        ->and($probe->performedBusinessWork)->toBeFalse()
        ->and($fiber->isTerminated())->toBeTrue()
        ->and($binding->runtime())->toBeNull();
});

test('closed coroutine scopes reject Runwire binding before executing callbacks', function (): void {
    $binding = new RunwireBinding();
    $runtime = omnibusRunwireRuntime(coroutines: true);
    $scope = null;
    $ran = false;
    (new CoroutineRuntime())->run(static function (CoroutineScope $activeScope) use (&$scope): void {
        $scope = $activeScope;
    });

    expect($scope)->toBeInstanceOf(CoroutineScope::class)
        ->and(fn() => $binding->withRunwire(
            $runtime,
            static function () use (&$ran): void {
                $ran = true;
            },
            scope: $scope,
        ))->toThrow(LogicException::class, 'already closed')
        ->and($ran)->toBeFalse()
        ->and($binding->scope())->toBeNull();

    (new CoroutineRuntime())->run(static function (CoroutineScope $activeScope) use ($binding, $runtime): void {
        expect($binding->withRunwire(
            $runtime,
            static fn(): string => 'open scope',
            scope: $activeScope,
        ))->toBe('open scope');
    });
});

test('a host closing its borrowed scope blocks business work inside an active binding', function (): void {
    $binding = new RunwireBinding();
    $runtime = omnibusRunwireRuntime(coroutines: true);
    $probe = new class {
        public bool $ran = false;
    };

    (new CoroutineRuntime())->run(static function (CoroutineScope $scope) use ($binding, $runtime, $probe): void {
        $binding->withRunwire($runtime, static function () use ($binding, $scope, $probe): void {
            $scope->close();

            expect(fn() => $binding->run(static function () use ($probe): void {
                $probe->ran = true;
            }))->toThrow(LogicException::class, 'already closed');
        }, scope: $scope);
    });

    expect($probe->ran)->toBeFalse()
        ->and($binding->scope())->toBeNull();
});

if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('posix_kill')) {
    test('an inherited active Runwire binding rejects operations in a forked process', function (): void {
        $binding = new RunwireBinding();
        $runtime = omnibusRunwireRuntime();

        $binding->withRunwire($runtime, static function () use ($binding): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Unable to fork the binding ownership probe.');
            }
            if ($pid === 0) {
                $signal = SIGUSR2;
                try {
                    $binding->run(static fn(): null => null);
                } catch (LogicException $failure) {
                    $signal = str_contains($failure->getMessage(), 'PID') ? SIGUSR1 : SIGUSR2;
                }

                pcntl_signal($signal, SIG_DFL);
                pcntl_sigprocmask(SIG_UNBLOCK, [$signal]);
                $childPid = getmypid();
                if (!is_int($childPid) || !posix_kill($childPid, $signal)) {
                    throw new RuntimeException('Unable to terminate the binding ownership probe.');
                }
                usleep(10_000);
                throw new RuntimeException('Binding ownership probe did not terminate.');
            }

            $status = 0;
            $reaped = pcntl_waitpid($pid, $status);
            $status = \Infocyph\Omnibus\Tests\Fixtures\IntegrationEnvironment::waitStatus($status);
            expect($reaped)->toBe($pid)
                ->and(pcntl_wifsignaled($status))->toBeTrue()
                ->and(pcntl_wtermsig($status))->toBe(SIGUSR1);
        });

        expect($binding->runtime())->toBeNull();
    });
}

test('Worker idle waiting borrows a Runwire coroutine scope and retains synchronous fallback', function (): void {
    $runtime = omnibusRunwireRuntime(coroutines: true);
    $request = RequestContext::create($runtime, requestId: 'coroutine-worker');
    $binding = new RunwireBinding();
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $consumer = new Consumer(
        new InMemoryTransport($clock),
        new HandlerInvoker(new HandlerMap([])),
        new ExponentialRetryStrategy(),
        new InMemoryFailureStore(),
        $clock,
        runwire: $binding,
    );
    $worker = new Worker(
        $consumer,
        new WorkerOptions(
            idleSleepSeconds: 0.001,
            maxIdleSleepSeconds: 0.001,
            idleJitterRatio: 0,
            maxRuntimeSeconds: 0.003,
        ),
    );

    $coroutines = new CoroutineRuntime();
    $coroutines->run(function (CoroutineScope $scope) use ($worker, $runtime, $request): void {
        $worker->withRunwire(
            $runtime,
            static function () use ($worker): void {
                $worker->run();
            },
            $request,
            $scope,
        );
    });

    $fallback = new RunwireBinding();
    $started = hrtime(true);
    $fallback->sleep(0.001);
    expect((hrtime(true) - $started) / 1_000_000_000)->toBeGreaterThanOrEqual(0.0005);
});


test('Runwire binding restores nested ownership after exceptions', function (): void {
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime, requestId: 'nested-request');
    $binding = new RunwireBinding();

    expect(fn() => $binding->withRunwire(
        $runtime,
        function () use ($binding, $runtime, $request): void {
            expect($binding->runtime())->toBe($runtime)
                ->and($binding->request())->toBe($request);

            $binding->withRunwire(
                $runtime,
                function () use ($binding, $runtime, $request): void {
                    expect($binding->runtime())->toBe($runtime)
                        ->and($binding->request())->toBe($request);
                },
            );

            throw new DomainException('nested-binding-failure');
        },
        $request,
    ))->toThrow(DomainException::class, 'nested-binding-failure');

    expect($binding->runtime())->toBeNull()
        ->and($binding->request())->toBeNull()
        ->and($binding->scope())->toBeNull();
});

test('Runwire binding isolates concurrent request ownership by Fiber', function (): void {
    $runtime = omnibusRunwireRuntime(coroutines: true);
    $leftRequest = RequestContext::create($runtime, requestId: 'left-request');
    $rightRequest = RequestContext::create($runtime, requestId: 'right-request');
    $binding = new RunwireBinding();
    $seen = [];
    $coroutines = new CoroutineRuntime();

    $coroutines->run(function (CoroutineScope $scope) use (
        $runtime,
        $leftRequest,
        $rightRequest,
        $binding,
        &$seen,
    ): void {
        $left = $scope->spawn(function () use ($scope, $runtime, $leftRequest, $binding, &$seen): void {
            $binding->withRunwire(
                $runtime,
                function () use ($scope, $binding, &$seen): void {
                    $seen[] = 'left-before:' . $binding->request()?->requestId;
                    $scope->yieldNow();
                    $seen[] = 'left-after:' . $binding->request()?->requestId;
                },
                $leftRequest,
                $scope,
            );
        });
        $right = $scope->spawn(function () use ($scope, $runtime, $rightRequest, $binding, &$seen): void {
            $binding->withRunwire(
                $runtime,
                function () use ($scope, $binding, &$seen): void {
                    $seen[] = 'right-before:' . $binding->request()?->requestId;
                    $scope->yieldNow();
                    $seen[] = 'right-after:' . $binding->request()?->requestId;
                },
                $rightRequest,
                $scope,
            );
        });

        $left->await();
        $right->await();
    });

    expect($seen)->toContain(
        'left-before:left-request',
        'left-after:left-request',
        'right-before:right-request',
        'right-after:right-request',
    )->and($binding->runtime())->toBeNull()
        ->and($binding->request())->toBeNull();
});

test('native dispatch resolves a passed context without retaining the request', function (): void {
    $provider = new class {
        public ?RunwireExecutionContext $context = null;
    };
    $binding = new RunwireBinding();
    $binding->setRunwireContextProvider(static fn(): ?RunwireExecutionContext => $provider->context);
    $transport = new InMemoryTransport(new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')));
    $bus = new MessageBus(new RouteMap([], new Route('memory', 'default')), new TransportRegistry(['memory' => $transport]), $binding);
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime);
    try {
        expect($bus->dispatch(new TestCommand('fallback'))->message)->toEqual(new TestCommand('fallback'));
        $provider->context = new RunwireExecutionContext($runtime, $request);
        expect($bus->dispatch(new TestCommand('borrowed'))->message)->toEqual(new TestCommand('borrowed'))
            ->and($binding->request())->toBe($request);
        $request->cancel(CancellationReason::HOST_CANCELLED);
        expect(fn() => $bus->dispatch(new TestCommand('cancelled')))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        $binding->cleanup(static fn(): bool => true);
        $provider->context = null;
        expect($binding->request())->toBeNull()
            ->and($bus->dispatch(new TestCommand('fallback-again'))->message)->toEqual(new TestCommand('fallback-again'));
    } finally {
        $request->complete();
    }
});

test('a Runwire cleanup completion error restores the original request', function (): void {
    $binding = new RunwireBinding();
    $runtime = omnibusRunwireRuntime();
    $request = RequestContext::create($runtime);
    try {
        $binding->withRunwire($runtime, static function () use ($binding, $request): void {
            $settle = static function () use ($binding): void {
                $cleanup = $binding->request();
                if (!$cleanup instanceof RequestContext) {
                    throw new LogicException('A cleanup request was expected.');
                }
                // Use Runwire's completion hook only to inject the lifecycle failure.
                new \ReflectionMethod(RequestContext::class, 'observeCompletion')->invoke(
                    $cleanup,
                    static function (): void {
                        throw new RuntimeException('cleanup completion failed');
                    },
                );
            };

            expect(fn() => $binding->cleanup($settle))
                ->toThrow(RuntimeException::class, 'cleanup completion failed')
                ->and($binding->request())->toBe($request)
                ->and($binding->run(static fn(): string => 'usable'))->toBe('usable');
        }, $request);
    } finally {
        $request->complete();
    }
});

test('provider-backed dispatch isolates overlapping Fibers and clears operation bindings after failure', function (): void {
    $runtime = omnibusRunwireRuntime();
    $one = RequestContext::create($runtime);
    $two = RequestContext::create($runtime);
    /** @var WeakMap<object, RunwireExecutionContext> $contexts */
    $contexts = new WeakMap();
    $binding = new RunwireBinding();
    $binding->setRunwireContextProvider(static function () use ($contexts): ?\Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? null : ($contexts[$fiber] ?? null);
    });
    $sender = new class($binding) implements Sender {
        public function __construct(private RunwireBinding $binding) {}
        /**
         * @throws LogicException
         * @throws \Infocyph\Runwire\Exception\CancelledException
         * @throws \Throwable
         */
        #[\Override]
        public function send(Envelope $envelope, string $queue): Envelope
        {
            unset($queue);
            $request = $this->binding->request();
            expect(Fiber::suspend($request))->toBeNull();
            expect($this->binding->request())->toBe($request);
            $this->binding->checkpoint();

            return $envelope;
        }
    };
    $bus = new MessageBus(new RouteMap(default: new Route('recording')), new TransportRegistry(['recording' => $sender]), $binding);
    $first = new Fiber(static fn() => $bus->dispatch(new TestCommand('one')));
    $second = new Fiber(static fn() => $bus->dispatch(new TestCommand('two')));
    $contexts[$first] = new \Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext($runtime, $one);
    $contexts[$second] = new \Infocyph\CacheLayer\Integration\Runwire\RunwireExecutionContext($runtime, $two);
    try {
        expect($first->start())->toBe($one)->and($second->start())->toBe($two);
        $one->cancel(CancellationReason::HOST_CANCELLED);
        expect(fn(): mixed => $first->resume())->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
        $second->resume();
        expect($second->getReturn())->toBeInstanceOf(Envelope::class)
            ->and($binding->request())->toBeNull();
        unset($contexts[$first], $contexts[$second]);
        $probe = new Fiber(static fn() => $binding->request());
        $probe->start();
        expect($probe->getReturn())->toBeNull();
    } finally {
        $one->complete();
        $two->complete();
    }
});

test('Runwire binding reports the earliest available deadline without retaining it', function (): void {
    $binding = new RunwireBinding();
    $runtime = omnibusRunwireRuntime(coroutines: true);
    $request = RequestContext::create($runtime, new RequestExecutionPolicy(maxExecutionSeconds: 120.0));
    $shorter = RequestContext::create($runtime, new RequestExecutionPolicy(maxExecutionSeconds: 60.0));

    try {
        expect($binding->remainingSeconds())->toBeNull()
            ->and($binding->withRunwire($runtime, $binding->remainingSeconds(...)))->toBeNull();

        $remaining = $binding->withRunwire($runtime, $binding->remainingSeconds(...), $request);
        expect($remaining)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(120.0);

        (new CoroutineRuntime())->runRequest($shorter, static function (CoroutineScope $scope) use ($binding, $runtime, $request): void {
            $scopeOnly = $binding->withRunwire($runtime, $binding->remainingSeconds(...), scope: $scope);
            $both = $binding->withRunwire($runtime, $binding->remainingSeconds(...), $request, $scope);

            expect($scopeOnly)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(60.0)
                ->and($both)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(60.0);
        });
        expect($binding->remainingSeconds())->toBeNull();
    } finally {
        $shorter->complete();
        $request->complete();
    }
});
