<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\HandledStamp;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Envelope\RouteStamp;
use Infocyph\Omnibus\Handler\AmbiguousHandler;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Routing\AmbiguousRoute;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Testing\RecordingSender;
use Infocyph\Omnibus\Tests\Fixtures\FirstMessageContract;
use Infocyph\Omnibus\Tests\Fixtures\SecondMessageContract;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\SyncTransport;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Omnibus\Transport\UnsupportedDelay;
use Stringable;

test('message bus dispatches synchronously through an explicit handler map', function (): void {
    $handlers = new HandlerMap([
        TestCommand::class => static fn(TestCommand $message): string => strtoupper($message->value),
    ]);
    $bus = new MessageBus(
        new RouteMap(),
        new TransportRegistry(['sync' => new SyncTransport(new HandlerInvoker($handlers))]),
    );

    $envelope = $bus->dispatch(new TestCommand('ready'));

    expect($envelope->last(HandledStamp::class)?->result)->toBe('READY')
        ->and($envelope->last(MessageIdStamp::class)?->id)->not->toBeEmpty();
});

test('route and handler maps resolve interface mappings', function (): void {
    $message = new class implements Stringable {
        #[\Override]
        public function __toString(): string
        {
            return 'mapped';
        }
    };
    $handlers = new HandlerMap([
        Stringable::class => static fn(Stringable $value): string => (string) $value,
    ]);
    $bus = new MessageBus(
        new RouteMap(),
        new TransportRegistry(['sync' => new SyncTransport(new HandlerInvoker($handlers))]),
    );

    expect($bus->dispatch($message)->last(HandledStamp::class)?->result)->toBe('mapped');
});

test('explicit envelope delay wins and sync transport refuses positive delay', function (): void {
    $sender = new RecordingSender();
    $bus = new MessageBus(
        new RouteMap([TestCommand::class => new Route('recording', 'work', 30)]),
        new TransportRegistry(['recording' => $sender]),
    );
    $sent = $bus->dispatch(new Envelope(
        new TestCommand('delayed'),
        [new DelayStamp(5)],
    ));

    expect($sent->last(DelayStamp::class)?->seconds)->toBe(5.0)
        ->and(fn() => (new SyncTransport(new HandlerInvoker(new HandlerMap([
            TestCommand::class => static fn(): null => null,
        ]))))->send($sent, 'work'))
        ->toThrow(UnsupportedDelay::class);
});

test('redispatch replaces transient route and handled stamps while preserving identity', function (): void {
    $handlers = new HandlerMap([
        TestCommand::class => static fn(TestCommand $message): string => strtoupper($message->value),
    ]);
    $sync = new MessageBus(
        new RouteMap(),
        new TransportRegistry(['sync' => new SyncTransport(new HandlerInvoker($handlers))]),
    );
    $handled = $sync->dispatch(new TestCommand('again'));
    $messageId = $handled->last(MessageIdStamp::class)?->id;

    $sender = new RecordingSender();
    $async = new MessageBus(
        new RouteMap([TestCommand::class => new Route('recording', 'work')]),
        new TransportRegistry(['recording' => $sender]),
    );
    $redispatched = $async->dispatch($handled);
    $redispatched = $async->dispatch($redispatched);

    expect($redispatched->all(RouteStamp::class))->toHaveCount(1)
        ->and($redispatched->last(HandledStamp::class))->toBeNull()
        ->and($redispatched->last(MessageIdStamp::class)?->id)->toBe($messageId)
        ->and($sender->count())->toBe(2);
});

test('conflicting interface maps fail deterministically', function (): void {
    $message = new class implements FirstMessageContract, SecondMessageContract {};
    $handlers = new HandlerMap([
        FirstMessageContract::class => static fn(): string => 'first',
        SecondMessageContract::class => static fn(): string => 'second',
    ]);
    $routes = new RouteMap([
        FirstMessageContract::class => new Route('one'),
        SecondMessageContract::class => new Route('two'),
    ]);

    expect(fn() => $handlers->for($message))->toThrow(AmbiguousHandler::class)
        ->and(fn() => $routes->for($message))->toThrow(AmbiguousRoute::class);
});

test('dispatch appends generated stamps in order without mutating the original envelope', function (): void {
    $sender = new RecordingSender();
    $bus = new MessageBus(
        new RouteMap([TestCommand::class => new Route('recording', 'work', 30)]),
        new TransportRegistry(['recording' => $sender]),
    );
    $original = new Envelope(new TestCommand('delayed'));
    $sent = $bus->dispatch($original);

    expect($original->stamps())->toBe([])
        ->and(array_map(static fn(object $stamp): string => $stamp::class, $sent->stamps()))
        ->toBe([MessageIdStamp::class, RouteStamp::class, DelayStamp::class])
        ->and($sent->last(DelayStamp::class)?->seconds)->toBe(30.0)
        ->and($sender->count())->toBe(1);
});

test('equivalent interface mappings resolve without constructing a match collection', function (): void {
    $message = new class implements FirstMessageContract, SecondMessageContract {};
    $first = new Route('same');
    $second = new Route('same');
    $handler = static fn(): string => 'same';
    $routes = new RouteMap([
        SecondMessageContract::class => $second,
        FirstMessageContract::class => $first,
    ]);
    $handlers = new HandlerMap([
        SecondMessageContract::class => $handler,
        FirstMessageContract::class => $handler,
    ]);
    $default = new Route('default');

    expect($routes->for($message))->toBe($first)
        ->and($routes->for($message))->toBe($first)
        ->and($handlers->for($message))->toBe($handler)
        ->and((new RouteMap(default: $default))->for($message))->toBe($default);
});

test('removing envelope stamps allocates only when a matching stamp exists', function (): void {
    $identity = new MessageIdStamp('stable');
    $delay = new DelayStamp(1.0);
    $route = new RouteStamp('sync', 'default');
    $handled = new HandledStamp('result');
    $original = new Envelope(new TestCommand('immutable'), [$identity, $route, $delay, $handled]);
    $filtered = $original->without(RouteStamp::class, HandledStamp::class);

    expect($original->without())->toBe($original)
        ->and($filtered->without(RouteStamp::class))->toBe($filtered)
        ->and($filtered->stamps())->toBe([$identity, $delay])
        ->and($original->stamps())->toBe([$identity, $route, $delay, $handled])
        ->and($filtered->message)->toBe($original->message);
});
