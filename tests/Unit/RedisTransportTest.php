<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use DateTimeImmutable;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Integration\Redis\CallbackRedisClient;
use Infocyph\Omnibus\Integration\Redis\RedisBackendStateCorruption;
use Infocyph\Omnibus\Integration\Redis\RedisTransport;
use Infocyph\Omnibus\Serialization\CallbackEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\CallbackMessageCodec;
use Infocyph\Omnibus\Serialization\CoreStampCodecs;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\MessageCodecRegistry;
use Infocyph\Omnibus\Serialization\StampCodecRegistry;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use Infocyph\Omnibus\Transport\InvalidReservation;
use Infocyph\Omnibus\Transport\ReservationReceipt;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * @throws \InvalidArgumentException
 */
function omnibusRedisSerializer(): JsonEnvelopeSerializer
{
    return new JsonEnvelopeSerializer(
        new MessageCodecRegistry([
            new CallbackMessageCodec(
                'test.command.v1',
                TestCommand::class,
                static fn(TestCommand $message): array => ['value' => $message->value],
                static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
            ),
        ]),
        new StampCodecRegistry(CoreStampCodecs::all()),
    );
}

test('Redis transport uses atomic scripts for delivery lifecycle', function (): void {
    $payload = null;
    $messageId = null;
    $commands = [];
    $client = new CallbackRedisClient(
        static function (string $command, string ...$arguments) use (&$payload, &$messageId, &$commands): mixed {
            $commands[] = [$command, $arguments[1] ?? null];
            $script = $arguments[0] ?? '';
            if (str_contains($script, 'HINCRBY')) {
                return ['row-1', $payload, '1', $messageId];
            }
            if (str_contains($script, 'HSET') && str_contains($script, 'ARGV[3]')) {
                $payload = $arguments[7] ?? null;
                $messageId = $arguments[9] ?? null;

                return 1;
            }

            return 1;
        },
    );
    $transport = new RedisTransport(
        $client,
        omnibusRedisSerializer(),
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );

    $sent = $transport->send(new Envelope(new TestCommand('redis')), 'work');
    $reservation = [...$transport->receive('work')][0];
    $transport->release($reservation);
    $redelivery = [...$transport->receive('work')][0];
    $transport->acknowledge($redelivery);

    expect($sent->last(MessageIdStamp::class))->toBeInstanceOf(MessageIdStamp::class)
        ->and($reservation->envelope()->message)->toEqual(new TestCommand('redis'))
        ->and($reservation->attempt)->toBe(1)
        ->and($commands)->toHaveCount(5);
});

test('reservation receipts reject tampering', function (): void {
    $receipt = ReservationReceipt::encode('row-1', 'token-1');

    expect(ReservationReceipt::decode($receipt))->toBe(['row-1', 'token-1'])
        ->and(fn() => ReservationReceipt::decode($receipt.'x'))
        ->toThrow(InvalidReservation::class);
});

test('Redis transport rejects malformed and overflowing backend responses', function (mixed $response): void {
    $transport = new RedisTransport(
        new CallbackRedisClient(static fn(): mixed => $response),
        omnibusRedisSerializer(),
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );

    expect(fn() => $transport->size('work'))->toThrow(UnexpectedValueException::class);
})->with([
    'negative' => [-1],
    'fractional' => ['1.5'],
    'overflow' => [(string) PHP_INT_MAX.'0'],
    'non scalar' => [[]],
]);

test('Redis transport rejects structural corruption but keeps malformed serializer payloads as poison', function (): void {
    $corrupt = new RedisTransport(
        new CallbackRedisClient(static fn(): array => ['__OMNIBUS_CORRUPT__', 'row-1', 'payload']),
        omnibusRedisSerializer(),
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );
    expect(fn() => [...$corrupt->receive('work')])
        ->toThrow(RedisBackendStateCorruption::class);

    $poison = new RedisTransport(
        new CallbackRedisClient(static fn(): array => ['row-2', '{broken', '1', 'message-id']),
        omnibusRedisSerializer(),
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );
    $reservation = [...$poison->receive('work')][0];

    expect($reservation->decodingFailure())->not->toBeNull()
        ->and($reservation->decodingFailure()?->payload)->toBe('{broken');
});

test('Redis transport rejects malformed batches hash-tag collisions and excessive limits', function (): void {
    $transport = new RedisTransport(
        new CallbackRedisClient(static fn(): array => ['incomplete']),
        omnibusRedisSerializer(),
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );

    expect(fn() => [...$transport->receive('work')])
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => [...$transport->receive('work{other}')])
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => [...$transport->receive('work', 1_001)])
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new RedisTransport(
            new CallbackRedisClient(static fn(): int => 1),
            omnibusRedisSerializer(),
            new FrozenClock(new DateTimeImmutable()),
            'prefix{collision}',
        ))->toThrow(InvalidArgumentException::class);
});

test('Redis decode cancellation propagates without a second settlement command', function (): void {
    $failure = new CancelledException(CancellationReason::HOST_CANCELLED);
    $serializer = TestSerializer::make();
    $cancelled = new CallbackEnvelopeSerializer(
        static fn(): never => throw $failure,
        $serializer->encode(...),
    );
    $calls = 0;
    $client = new CallbackRedisClient(static function () use (&$calls): array {
        $calls++;

        return ['row-1', 'raw', '1', 'stable-id'];
    });
    $transport = new RedisTransport(
        $client,
        $cancelled,
        new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00')),
    );
    expect(fn() => [...$transport->receive('work')])->toThrow(CancelledException::class)
        ->and($calls)->toBe(1);
});
