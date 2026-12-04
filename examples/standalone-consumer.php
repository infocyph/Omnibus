<?php

declare(strict_types=1);

use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\Worker;
use Infocyph\Omnibus\Consumer\WorkerLifecycle;
use Infocyph\Omnibus\Consumer\WorkerOptions;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Event\EventDispatcher;
use Infocyph\Omnibus\Event\ListenerMap;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureManager;
use Infocyph\Omnibus\Failure\InMemoryFailureStore;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

require $argv[1] ?? dirname(__DIR__) . '/vendor/autoload.php';

final readonly class ExampleWork
{
    public function __construct(public string $key) {}
}

final readonly class ExampleWorkCompleted
{
    public function __construct(public string $key) {}
}

/** @throws RuntimeException */
function requireExampleDispatcher(object $dispatcher): EventDispatcherInterface
{
    if (!$dispatcher instanceof EventDispatcherInterface) {
        throw new RuntimeException('Event dispatch must respect the PSR-14 contract.');
    }

    return $dispatcher;
}

/**
 * @param array<string,bool> $effects
 * @param list<string> $events
 * @param list<string> $expected
 * @throws RuntimeException
 */
function assertExampleEffects(array $effects, array $events, array $expected): void
{
    if (count($effects) !== count($expected) || $events !== $expected) {
        throw new RuntimeException('Example idempotent effects or event order are invalid.');
    }
}

$clock = new class implements ClockInterface {
    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
};
$transport = new InMemoryTransport($clock);
$effects = [];
$events = [];
$listenerProvider = new ListenerMap([
    ExampleWorkCompleted::class => [static function (ExampleWorkCompleted $event) use (&$events): void {
        $events[] = $event->key;
    }],
]);
$eventDispatcher = requireExampleDispatcher(new EventDispatcher($listenerProvider));
$invoker = new HandlerInvoker(new HandlerMap([
    ExampleWork::class => static function (ExampleWork $message) use (&$effects, $eventDispatcher): void {
        if (isset($effects[$message->key])) {
            return;
        }

        $effects[$message->key] = true;
        $eventDispatcher->dispatch(new ExampleWorkCompleted($message->key));
    },
]));
$bus = new MessageBus(
    new RouteMap([ExampleWork::class => new Route('memory', 'work')]),
    new TransportRegistry(['memory' => $transport]),
);
$failures = new InMemoryFailureStore($clock);
$consumer = new Consumer(
    $transport,
    $invoker,
    new ExponentialRetryStrategy(initialDelaySeconds: 0.0),
    $failures,
    $clock,
);
$lifecycle = new class implements WorkerLifecycle {
    public int $heartbeats = 0;

    #[\Override]
    public function heartbeat(): void
    {
        $this->heartbeats++;
    }

    #[\Override]
    public function stopRequested(): bool
    {
        return false;
    }
};

$bus->dispatch(new ExampleWork('same-business-key'));
$bus->dispatch(new ExampleWork('same-business-key'));
$worker = new Worker($consumer, new WorkerOptions(
    queue: 'work',
    prefetch: 2,
    maxMessages: 2,
    idleSleepSeconds: 0.0,
    maxIdleSleepSeconds: 0.0,
));
$worker->runManaged($lifecycle);

assertExampleEffects($effects, $events, ['same-business-key']);
if ($transport->size('work') !== 0 || $failures->all() !== []
    || $lifecycle->heartbeats < 2) {
    throw new RuntimeException('Standalone consumer, lifecycle, event or idempotency check failed.');
}

$failures->add(FailedMessage::decoded(
    'failed-example',
    'work',
    new Envelope(new ExampleWork('replayed-business-key')),
    1,
    $clock->now(),
    RuntimeException::class,
    'simulated-failure',
));
$manager = new FailureManager($failures);
$manager->retry('failed-example', $transport, 'work');
$replayed = $consumer->run('work');
assertExampleEffects($effects, $events, ['same-business-key', 'replayed-business-key']);
if ($replayed->succeeded !== 1 || $failures->find('failed-example') !== null) {
    throw new RuntimeException('Failure claim/replay and idempotent recovery failed.');
}

fwrite(STDOUT, "standalone-consumer-ok\n");
