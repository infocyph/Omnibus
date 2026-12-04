<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use DateTimeImmutable;
use Infocyph\Omnibus\Event\EventDispatcher;
use Infocyph\Omnibus\Event\ListenerMap;
use Infocyph\Omnibus\Event\QueuedListener;
use Infocyph\Omnibus\Event\QueuedListenerNotConfigured;
use Infocyph\Omnibus\Event\ShouldQueue;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\QueuedTestListener;
use Infocyph\Omnibus\Tests\Fixtures\TestEvent;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\SyncTransport;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use RuntimeException;
use UnexpectedValueException;

test('event dispatcher invokes synchronous listeners in configured order', function (): void {
    $calls = [];
    $dispatcher = new EventDispatcher(new ListenerMap([
        TestEvent::class => [
            static function (TestEvent $event) use (&$calls): void {
                $calls[] = 'first:' . $event->value;
            },
            static function (TestEvent $event) use (&$calls): void {
                $calls[] = 'second:' . $event->value;
            },
        ],
    ]));

    $event = new TestEvent('created');

    expect($dispatcher->dispatch($event))->toBe($event)
        ->and($calls)->toBe(['first:created', 'second:created']);
});

test('queued listeners use the message bus without executing synchronously', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $bus = new MessageBus(
        new RouteMap([QueuedListener::class => new Route('memory', 'listeners')]),
        new TransportRegistry([
            'memory' => $transport,
            'sync' => new SyncTransport(new HandlerInvoker(new HandlerMap([]))),
        ]),
    );
    $dispatcher = new EventDispatcher(
        new ListenerMap([TestEvent::class => [new QueuedTestListener()]]),
        $bus,
    );

    $dispatcher->dispatch(new TestEvent('queued'));

    expect($transport->size('listeners'))->toBe(1);
});

test('marker-only queued listeners and stoppable order follow the queued contract', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $marker = new class implements ShouldQueue {};
    $bus = new MessageBus(
        new RouteMap([QueuedListener::class => new Route('memory', 'listeners')]),
        new TransportRegistry(['memory' => $transport]),
    );

    (new EventDispatcher(new ListenerMap([TestEvent::class => [$marker]]), $bus))
        ->dispatch(new TestEvent('queued'));

    expect($transport->size('listeners'))->toBe(1)
        ->and(fn() => (new EventDispatcher(new ListenerMap([
            TestEvent::class => [$marker],
        ])))->dispatch(new TestEvent('missing-bus')))
        ->toThrow(QueuedListenerNotConfigured::class);

    $event = new class implements StoppableEventInterface {
        public bool $stopped = false;

        #[\Override]
        public function isPropagationStopped(): bool
        {
            return $this->stopped;
        }
    };
    $calls = 0;
    (new EventDispatcher(new ListenerMap([
        $event::class => [
            static function (object $received) use (&$calls, $event): void {
                if ($received !== $event) {
                    throw new RuntimeException('Unexpected event identity.');
                }
                $calls++;
                $event->stopped = true;
            },
            static function () use (&$calls): void {
                $calls++;
            },
        ],
    ])))->dispatch($event);

    expect($calls)->toBe(1);
});

test('external listener providers returning empty arrays fail through the listener contract', function (): void {
    $provider = new class implements ListenerProviderInterface {
        /** @return iterable<array<never, never>> */
        #[\Override]
        public function getListenersForEvent(object $event): iterable
        {
            unset($event);

            return [[]];
        }
    };

    expect(fn() => (new EventDispatcher($provider))->dispatch(new TestEvent('invalid')))
        ->toThrow(UnexpectedValueException::class, 'Listener providers must return callables');
});
