<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use DateTimeImmutable;
use DomainException;
use Infocyph\Omnibus\Consumer\DirectExecutionScope;
use Infocyph\Omnibus\Envelope\AttemptStamp;
use Infocyph\Omnibus\Envelope\BatchStamp;
use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\EnqueuedAtStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\HandledStamp;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Envelope\RouteStamp;
use Infocyph\Omnibus\Envelope\UniqueStamp;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureManager;
use Infocyph\Omnibus\Failure\FailureNotFound;
use Infocyph\Omnibus\Failure\FailureRemovalAfterRetryFailed;
use Infocyph\Omnibus\Failure\FailureRetryClaim;
use Infocyph\Omnibus\Failure\FailureRetryClaimUnavailable;
use Infocyph\Omnibus\Failure\FailureStore;
use Infocyph\Omnibus\Failure\InMemoryFailureStore;
use Infocyph\Omnibus\Failure\UndecodableFailure;
use Infocyph\Omnibus\Failure\WorkflowFailureRequiresRecovery;
use Infocyph\Omnibus\Serialization\DecodeFailure;
use Infocyph\Omnibus\Telemetry\ObservedExecutionScope;
use Infocyph\Omnibus\Telemetry\ObservedFailureStore;
use Infocyph\Omnibus\Telemetry\ObservedTransport;
use Infocyph\Omnibus\Telemetry\TelemetrySink;
use Infocyph\Omnibus\Testing\RecordingSender;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\Sender;
use InvalidArgumentException;
use JsonException;
use Psr\Clock\ClockInterface;
use RuntimeException;

test('failure manager retries decoded messages only after a successful send', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $store = new InMemoryFailureStore();
    $store->add(FailedMessage::decoded(
        'decoded',
        'work',
        new Envelope(new TestCommand('retry')),
        1,
        $clock->now(),
        RuntimeException::class,
        'down',
    ));
    $store->add(FailedMessage::undecodable(
        'raw',
        'work',
        '{broken',
        1,
        $clock->now(),
        JsonException::class,
        'Syntax error',
    ));
    $manager = new FailureManager($store);
    $sender = new RecordingSender();

    $manager->retry('decoded', $sender);

    expect($sender->count())->toBe(1)
        ->and($store->find('decoded'))->toBeNull()
        ->and(fn() => $manager->retry('missing', $sender))
        ->toThrow(FailureNotFound::class)
        ->and(fn() => $manager->retry('raw', $sender))
        ->toThrow(UndecodableFailure::class)
        ->and($manager->forget('raw'))->toBeTrue()
        ->and($manager->flush())->toBe(0);
});

test('failure retry claims exclude overlap, recover after expiry, and retain ambiguous send claims', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $store = new InMemoryFailureStore($clock);
    $failure = FailedMessage::decoded(
        'claimed',
        'work',
        new Envelope(new TestCommand('retry')),
        1,
        $clock->now(),
        RuntimeException::class,
        'failed',
    );
    $store->add($failure);

    $stale = $store->claimRetry('claimed', 1);
    expect(fn() => $store->claimRetry('claimed', 1))
        ->toThrow(FailureRetryClaimUnavailable::class);

    $clock->advance('+2 seconds');
    $current = $store->claimRetry('claimed', 1);
    expect($store->releaseRetry($stale))->toBeFalse()
        ->and($store->releaseRetry($current))->toBeTrue();

    $failingSender = new class implements Sender {
        /**
         * @throws RuntimeException
         */
        #[\Override]
        public function send(Envelope $envelope, string $queue): Envelope
        {
            throw new RuntimeException(sprintf(
                'send unavailable for %s on %s',
                $envelope->message::class,
                $queue,
            ));
        }
    };
    $manager = new FailureManager($store);
    expect(fn() => $manager->retry('claimed', $failingSender))
        ->toThrow(RuntimeException::class, 'send unavailable')
        ->and(fn() => $manager->retry('claimed', new RecordingSender()))
        ->toThrow(FailureRetryClaimUnavailable::class);

    $clock->advance('+31 seconds');
    $sent = $manager->retry('claimed', new RecordingSender());
    expect($sent->message)->toEqual(new TestCommand('retry'))
        ->and($store->find('claimed'))->toBeNull();
});

test('in-memory failure re-failure invalidates stale retry state and rejects older writes', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $store = new InMemoryFailureStore($clock);
    $first = FailedMessage::decoded(
        'same-message',
        'work',
        new Envelope(new TestCommand('first')),
        1,
        $clock->now(),
        RuntimeException::class,
        'first',
    );
    $store->add($first);
    $claim = $store->claimRetry('same-message');
    expect($store->markRetrySent($claim))->toBeTrue();

    $clock->advance('+1 second');
    $second = FailedMessage::decoded(
        'same-message',
        'work',
        new Envelope(new TestCommand('second')),
        2,
        $clock->now(),
        DomainException::class,
        'second',
    );
    $store->add($second);

    expect($store->removeRetried($claim))->toBeFalse()
        ->and($store->find('same-message')?->attempt)->toBe(2)
        ->and($store->claimRetry('same-message')->failure->attempt)->toBe(2);

    $store->add($first);
    expect($store->find('same-message')?->attempt)->toBe(2);
});

test('manual retry strips lifecycle state and rejects workflow replay', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $store = new InMemoryFailureStore();
    $store->add(FailedMessage::decoded(
        'normal',
        'work',
        new Envelope(new TestCommand('retry'), [
            new MessageIdStamp('stable-id'),
            new AttemptStamp(4),
            new EnqueuedAtStamp(1),
            new UniqueStamp('key', 'token', 30),
            new RouteStamp('old', 'old'),
            new DelayStamp(10),
            new HandledStamp('old'),
        ]),
        4,
        $clock->now(),
        RuntimeException::class,
        'failed',
    ));
    $store->add(FailedMessage::decoded(
        'workflow',
        'work',
        new Envelope(new TestCommand('workflow'), [
            new BatchStamp('workflow-id', 'item-id', 0),
        ]),
        1,
        $clock->now(),
        RuntimeException::class,
        'failed',
    ));
    $sender = new RecordingSender();
    $manager = new FailureManager($store);

    $manager->retry('normal', $sender);
    $replayed = $sender->sent()[0]['envelope'];

    expect($replayed->last(MessageIdStamp::class)?->id)->toBe('stable-id')
        ->and($replayed->last(AttemptStamp::class))->toBeNull()
        ->and($replayed->last(EnqueuedAtStamp::class))->toBeNull()
        ->and($replayed->last(UniqueStamp::class))->toBeNull()
        ->and($replayed->last(RouteStamp::class))->toBeNull()
        ->and($replayed->last(DelayStamp::class))->toBeNull()
        ->and($replayed->last(HandledStamp::class))->toBeNull()
        ->and(fn() => $manager->retry('workflow', $sender))
        ->toThrow(WorkflowFailureRequiresRecovery::class);
});

test('post-send failure removal is explicit and failure reasons are bounded', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $failure = FailedMessage::decoded(
        'stuck',
        'work',
        new Envelope(new TestCommand('retry')),
        1,
        $clock->now(),
        RuntimeException::class,
        str_repeat('x', 20_000),
    );
    $store = new class($failure) implements FailureStore {
        public function __construct(private readonly FailedMessage $failure) {}

        #[\Override]
        public function add(FailedMessage $failure): void {}

        #[\Override]
        public function all(int $limit = 100): array
        {
            return $limit > 0 ? [$this->failure] : [];
        }

        #[\Override]
        public function clear(): int
        {
            return 0;
        }

        /**
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function claimRetry(string $id, float $leaseSeconds = 30.0): FailureRetryClaim
        {
            return new FailureRetryClaim(
                $this->failure,
                'claim-'.$id,
                (int) ceil($leaseSeconds),
            );
        }

        #[\Override]
        public function find(string $id): ?FailedMessage
        {
            return $id === $this->failure->id ? $this->failure : null;
        }

        #[\Override]
        public function prune(DateTimeImmutable $before): int
        {
            return $before > $this->failure->failedAt ? 1 : 0;
        }

        #[\Override]
        public function markRetrySent(FailureRetryClaim $claim): bool
        {
            return $claim->failure->id === $this->failure->id;
        }

        #[\Override]
        public function remove(string $id): bool
        {
            unset($id);

            return false;
        }

        #[\Override]
        public function removeRetried(FailureRetryClaim $claim): bool
        {
            return $claim->token === '';
        }

        #[\Override]
        public function releaseRetry(FailureRetryClaim $claim): bool
        {
            return $claim->token !== '';
        }
    };
    $sender = new RecordingSender();

    expect(strlen($failure->reason))->toBe(16_384)
        ->and(fn() => (new FailureManager($store))->retry('stuck', $sender))
        ->toThrow(FailureRemovalAfterRetryFailed::class)
        ->and($sender->count())->toBe(1);
});

test('failure inputs reject unsafe direct IDs and share one reason bound', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $reason = str_repeat('r', 20_000);
    $decoded = new DecodeFailure('raw', JsonException::class, $reason);

    expect(strlen($decoded->reason))->toBe(16_384)
        ->and(fn() => FailedMessage::undecodable(
            "unsafe\nid",
            'work',
            'raw',
            1,
            $clock->now(),
            JsonException::class,
            $reason,
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => FailedMessage::undecodable(
            str_repeat('i', 192),
            'work',
            'raw',
            1,
            $clock->now(),
            JsonException::class,
            $reason,
        ))->toThrow(InvalidArgumentException::class);
});

test('telemetry decorators expose queue and execution measurements only when selected', function (): void {
    $metrics = [];
    $sink = new class($metrics) implements TelemetrySink {
        /** @var list<string> */
        public array $metrics;

        /** @param list<string> $metrics */
        public function __construct(array &$metrics)
        {
            $this->metrics = &$metrics;
        }

        #[\Override]
        public function record(string $metric, float|int $value, array $attributes = []): void
        {
            $this->metrics[] = sprintf('%s:%s:%d', $metric, (string) $value, count($attributes));
        }
    };
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new ObservedTransport(
        new InMemoryTransport($clock),
        $sink,
        $clock,
        'memory',
    );
    $transport->send(new Envelope(new TestCommand('observed')), 'work');
    $clock->advance('+1 second');
    $reservation = [...$transport->receive('work')][0];
    $scope = new ObservedExecutionScope(new DirectExecutionScope(), $sink);
    $scope->run($reservation->envelope(), static fn(): null => null);
    $transport->acknowledge($reservation);
    $transport->size('work');

    expect(array_filter(
        $metrics,
        static fn(string $metric): bool => str_starts_with($metric, 'queue.age_ms:'),
    ))->not->toBe([])
        ->and(array_filter(
            $metrics,
            static fn(string $metric): bool => str_starts_with($metric, 'queue.processing.succeeded:'),
        ))->not->toBe([]);
});

test('telemetry exporter failures never change queue failure or handler outcomes', function (): void {
    $telemetry = new class implements TelemetrySink {
        /**
         * @throws RuntimeException
         */
        #[\Override]
        public function record(string $metric, float|int $value, array $attributes = []): void
        {
            throw new RuntimeException(sprintf(
                'telemetry unavailable for %s=%s with %d attributes',
                $metric,
                (string) $value,
                count($attributes),
            ));
        }
    };
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new ObservedTransport(new InMemoryTransport($clock), $telemetry, $clock, 'memory');
    $sent = $transport->send(new Envelope(new TestCommand('safe')), 'work');
    $reservation = [...$transport->receive('work')][0];
    $transport->acknowledge($reservation);

    $store = new InMemoryFailureStore();
    $observedFailures = new ObservedFailureStore($store, $telemetry);
    $observedFailures->add(FailedMessage::decoded(
        'failed',
        'work',
        $sent,
        1,
        $clock->now(),
        RuntimeException::class,
        'handler failed',
    ));
    $scope = new ObservedExecutionScope(new DirectExecutionScope(), $telemetry);

    expect($transport->size('work'))->toBe(0)
        ->and($store->find('failed'))->not->toBeNull()
        ->and(fn(): mixed => $scope->run(
            new Envelope(new TestCommand('handler')),
            static fn() => throw new DomainException('original handler failure'),
        ))->toThrow(DomainException::class, 'original handler failure')
        ->and($scope->run(
            new Envelope(new TestCommand('success')),
            static fn(): string => 'result',
        ))->toBe('result');
});

test('telemetry clock failures do not prevent publication or reservation settlement', function (bool $throws): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $telemetryClock = new class($throws) implements ClockInterface {
        public function __construct(private readonly bool $throws) {}

        /** @throws RuntimeException */
        #[\Override]
        public function now(): DateTimeImmutable
        {
            if ($this->throws) {
                throw new RuntimeException('Telemetry clock unavailable.');
            }

            return new DateTimeImmutable('1969-12-31T23:59:59+00:00');
        }
    };
    $telemetry = new class implements TelemetrySink {
        /** @var list<string> */
        public array $metrics = [];

        #[\Override]
        public function record(string $metric, float|int $value, array $attributes = []): void
        {
            $this->metrics[] = sprintf('%s:%s:%d', $metric, (string) $value, count($attributes));
        }
    };
    $inner = new InMemoryTransport($clock);
    $transport = new ObservedTransport($inner, $telemetry, $telemetryClock, 'memory');
    $sent = $transport->send(new Envelope(new TestCommand('safe')), 'work');
    expect($sent->last(EnqueuedAtStamp::class))->toBeNull();

    $inner->send(new Envelope(new TestCommand('stamped'), [new EnqueuedAtStamp(1)]), 'work');
    $reservations = [...$transport->receive('work', 2)];
    expect($reservations)->toHaveCount(2);
    foreach ($reservations as $reservation) {
        $transport->acknowledge($reservation);
    }

    expect($transport->size('work'))->toBe(0)
        ->and($telemetry->metrics)->toContain('queue.enqueued:1:2', 'queue.received:2:2', 'queue.acknowledged:1:2')
        ->and(array_filter($telemetry->metrics, static fn(string $metric): bool => str_starts_with($metric, 'queue.age_ms:')))->toBe([]);
})->with([false, true]);

test('failure reasons remain valid bounded database text without modifying raw payloads', function (): void {
    $reason = "invalid\xFF\0reason";
    $payload = "\x00\xFFraw";
    $decode = new DecodeFailure($payload, JsonException::class, $reason);
    $failure = FailedMessage::undecodable(
        'invalid-reason',
        'work',
        $payload,
        1,
        new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        JsonException::class,
        $reason,
    );
    expect($decode->reason)->toBe("invalid\u{FFFD}\u{FFFD}reason")
        ->and($failure->reason)->toBe($decode->reason)
        ->and($failure->payload)->toBe($payload)
        ->and($decode->payload)->toBe($payload);

    $long = new DecodeFailure($payload, JsonException::class, str_repeat('é', 8_191) . '€');
    expect(preg_match('//u', $long->reason))->toBe(1)
        ->and(strlen($long->reason))->toBeLessThanOrEqual(16_384)
        ->and($long->reason)->toStartWith(str_repeat('é', 8_191));
});

test('anonymous failure classes omit runtime-specific source paths', function (): void {
    $exception = new class('failure') extends RuntimeException {};
    $decode = DecodeFailure::fromThrowable('raw', $exception);
    $failure = FailedMessage::undecodable(
        'anonymous-class',
        'work',
        'raw',
        1,
        new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        $exception::class,
        $exception->getMessage(),
    );
    expect($decode->failureClass)->toBe(RuntimeException::class . '@anonymous')
        ->and($failure->failureClass)->toBe($decode->failureClass)
        ->and($failure->reason)->toBe('failure')
        ->and($failure->payload)->toBe('raw');
});

test('in-memory failure listing preserves insertion order and list keys within the requested limit', function (): void {
    $store = new InMemoryFailureStore();
    $now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
    foreach (['third', 'first', 'second'] as $id) {
        $store->add(FailedMessage::decoded(
            $id,
            'work',
            new Envelope(new TestCommand($id)),
            1,
            $now,
            RuntimeException::class,
            'failed',
        ));
    }

    expect(array_keys($store->all(2)))->toBe([0, 1])
        ->and(array_map(static fn(FailedMessage $failure): string => $failure->id, $store->all(2)))
        ->toBe(['third', 'first'])
        ->and($store->all())->toHaveCount(3);
});

test('execution metrics omit anonymous class source paths and process-local suffixes', function (): void {
    $sink = new class implements TelemetrySink {
        /** @var array<string, array<string, bool|float|int|string>> */
        public array $attributes = [];

        #[\Override]
        public function record(string $metric, float|int $value, array $attributes = []): void
        {
            unset($value);
            $this->attributes[$metric] = $attributes;
        }
    };
    $scope = new ObservedExecutionScope(new DirectExecutionScope(), $sink);
    $message = new class {};
    $failure = new class('handler failed') extends RuntimeException {};

    expect(fn(): mixed => $scope->run(new Envelope($message), static fn(): never => throw $failure))
        ->toThrow(RuntimeException::class, 'handler failed')
        ->and($sink->attributes['queue.processing.failed'])->toBe([
            'message' => 'class@anonymous',
            'failure' => RuntimeException::class . '@anonymous',
        ])
        ->and($sink->attributes['queue.processing.duration_ms'])->toBe([
            'message' => 'class@anonymous',
        ]);
});
