<?php

declare(strict_types=1);

use Infocyph\Omnibus\Broadcasting\Broadcast;
use Infocyph\Omnibus\Broadcasting\BroadcastHandler;
use Infocyph\Omnibus\Broadcasting\Broadcaster;
use Infocyph\Omnibus\Broadcasting\Channel;

test('broadcast handler delegates a bounded provider-neutral message', function (): void {
    $broadcaster = new class implements Broadcaster {
        /** @var list<Broadcast> */
        public array $sent = [];

        #[\Override]
        public function broadcast(Broadcast $broadcast): void
        {
            $this->sent[] = $broadcast;
        }
    };
    $message = new Broadcast(
        'order.updated',
        [new Channel('orders.42', private: true)],
        ['status' => 'paid'],
    );

    (new BroadcastHandler($broadcaster))($message);

    expect($broadcaster->sent)->toHaveCount(1)
        ->and($broadcaster->sent[0])->toBe($message);
});

test('presence channels cannot be public', function (): void {
    expect(fn() => new Channel('presence.orders', presence: true))
        ->toThrow(InvalidArgumentException::class);
});

test('broadcast payloads are recursively JSON-safe and byte bounded', function (): void {
    expect(new Broadcast(
        'safe',
        [new Channel('channel')],
        ['items' => [['amount' => 10.5, 'paid' => true]]],
    )->payload)->toBe(['items' => [['amount' => 10.5, 'paid' => true]]])
        ->and(fn() => new Broadcast(
            'object',
            [new Channel('channel')],
            ['invalid' => new stdClass()],
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast(
            'nan',
            [new Channel('channel')],
            ['invalid' => NAN],
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast(
            'large',
            [new Channel('channel')],
            ['value' => str_repeat('x', 32)],
            maximumPayloadBytes: 16,
        ))->toThrow(LengthException::class);
});

test('broadcast recursion guards reject cyclic and excessively deep payloads', function (): void {
    $self = [];
    $self['self'] = &$self;
    $left = [];
    $right = ['left' => &$left];
    $left['right'] = &$right;
    $deep = 'leaf';
    for ($depth = 0; $depth < 70; $depth++) {
        $deep = ['child' => $deep];
    }
    $resource = fopen('php://memory', 'rb');

    expect(fn() => new Broadcast('self', [new Channel('channel')], $self))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast('mutual', [new Channel('channel')], $left))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast('deep', [new Channel('channel')], ['deep' => $deep]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast('resource', [new Channel('channel')], ['value' => $resource]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast('infinity', [new Channel('channel')], ['value' => INF]))
        ->toThrow(InvalidArgumentException::class);

    if (is_resource($resource)) {
        fclose($resource);
    }
});

test('broadcast rejects nested JsonSerializable objects without calling serialization hooks', function (): void {
    $value = new class implements JsonSerializable {
        public int $calls = 0;

        /** @return array{unexpected: true} */
        #[\Override]
        public function jsonSerialize(): array
        {
            $this->calls++;

            return ['unexpected' => true];
        }
    };
    expect(fn() => new Broadcast('object', [new Channel('channel')], ['nested' => ['value' => $value]]))
        ->toThrow(InvalidArgumentException::class)
        ->and($value->calls)->toBe(0);
});

test('broadcast names require valid UTF-8 without ASCII control characters', function (): void {
    expect(fn() => new Channel("invalid\xFF"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast("invalid\xFF", [new Channel('valid')], []))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Channel("invalid\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Broadcast("invalid\0", [new Channel('valid')], []))
        ->toThrow(InvalidArgumentException::class)
        ->and(new Broadcast('événement', [new Channel('canal-é')], [])->event)->toBe('événement');
});
