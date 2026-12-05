<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Feature;

use DateTimeImmutable;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureRetryClaim;
use Infocyph\Omnibus\Failure\FailureStore;
use Infocyph\Omnibus\Failure\InMemoryFailureStore;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Serialization\DecodeFailure;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\Receiver;
use Infocyph\Omnibus\Transport\Reservation;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;

test('settlement failures propagate without being treated as handler failures', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $reservation = Reservation::decoded(
        'receipt',
        'default',
        new Envelope(new TestCommand('handled')),
        1,
        'handled-message',
    );
    $receiver = new class($reservation) implements Receiver {
        public int $released = 0;

        public int $rejected = 0;

        public function __construct(private readonly Reservation $reservation) {}

        /**
         * @throws RuntimeException
         */
        #[\Override]
        public function acknowledge(Reservation $reservation): void
        {
            throw new RuntimeException('acknowledgement unavailable for '.$reservation->receipt);
        }

        #[\Override]
        public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
        {
            if ($queue === '' || $limit < 1 || $visibilitySeconds <= 0.0) {
                return [];
            }

            return [$this->reservation];
        }

        #[\Override]
        public function reject(Reservation $reservation): void
        {
            $this->rejected += $reservation->attempt;
        }

        #[\Override]
        public function release(Reservation $reservation, float $delaySeconds = 0.0): void
        {
            $this->released += $reservation->attempt + (int) $delaySeconds;
        }

        #[\Override]
        public function size(string $queue): int
        {
            return $queue === 'default' ? 0 : 1;
        }
    };
    $handled = 0;
    $consumer = new Consumer(
        $receiver,
        new HandlerInvoker(new HandlerMap([
            TestCommand::class => static function () use (&$handled): void {
                $handled++;
            },
        ])),
        new ExponentialRetryStrategy(maximumAttempts: 10),
        new InMemoryFailureStore(),
        $clock,
    );

    expect(fn() => $consumer->run())
        ->toThrow(RuntimeException::class, 'acknowledgement unavailable')
        ->and($handled)->toBe(1)
        ->and($receiver->released)->toBe(0)
        ->and($receiver->rejected)->toBe(0);
});

test('terminal failure persistence precedes destructive rejection', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $transport->send(new Envelope(new TestCommand('terminal')), 'default');
    $failures = new class implements FailureStore {
        /**
         * @throws RuntimeException
         */
        #[\Override]
        public function add(FailedMessage $failure): void
        {
            throw new RuntimeException('failure store unavailable for '.$failure->id);
        }

        #[\Override]
        public function all(int $limit = 100): array
        {
            return $limit > 0 ? [] : throw new InvalidArgumentException();
        }

        #[\Override]
        public function clear(): int
        {
            return 0;
        }

        /**
         * @throws LogicException
         */
        #[\Override]
        public function claimRetry(string $id, float $leaseSeconds = 30.0): FailureRetryClaim
        {
            throw new LogicException(sprintf(
                'Retry of "%s" for %.1f seconds is not used by this fixture.',
                $id,
                $leaseSeconds,
            ));
        }

        #[\Override]
        public function find(string $id): ?FailedMessage
        {
            return $id === '' ? throw new InvalidArgumentException() : null;
        }

        #[\Override]
        public function prune(DateTimeImmutable $before): int
        {
            return $before->getTimestamp() > 0 ? 0 : 1;
        }

        #[\Override]
        public function markRetrySent(FailureRetryClaim $claim): bool
        {
            return $claim->token === '';
        }

        #[\Override]
        public function remove(string $id): bool
        {
            return $id === 'present';
        }

        #[\Override]
        public function removeRetried(FailureRetryClaim $claim): bool
        {
            return $claim->token === '';
        }

        #[\Override]
        public function releaseRetry(FailureRetryClaim $claim): bool
        {
            return $claim->token === '';
        }
    };
    $consumer = new Consumer(
        $transport,
        new HandlerInvoker(new HandlerMap([
            TestCommand::class => static fn() => throw new RuntimeException('handler failed'),
        ])),
        new ExponentialRetryStrategy(maximumAttempts: 1),
        $failures,
        $clock,
    );

    expect(fn() => $consumer->run())
        ->toThrow(RuntimeException::class, 'failure store unavailable')
        ->and($transport->size('default'))->toBe(0);

    $clock->advance('+61 seconds');
    expect($transport->size('default'))->toBe(1);
});

test('a missing handler is terminal even when retry capacity remains', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $failures = new InMemoryFailureStore();
    $sent = $transport->send(new Envelope(new TestCommand('unmapped')), 'default');
    $consumer = new Consumer(
        $transport,
        new HandlerInvoker(new HandlerMap([])),
        new ExponentialRetryStrategy(maximumAttempts: 100),
        $failures,
        $clock,
    );

    $result = $consumer->run();

    expect($result->failed)->toBe(1)
        ->and($result->released)->toBe(0)
        ->and($transport->size('default'))->toBe(0)
        ->and($failures->all())->toHaveCount(1)
        ->and($failures->all()[0]->envelope?->message)->toBe($sent->message);
});

test('poison reservations prefer their stable message identity over unsafe provider receipts', function (string $receipt): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $receiver = new class($receipt) implements Receiver {
        public function __construct(private readonly string $receipt) {}

        #[\Override]
        public function acknowledge(Reservation $reservation): void {}

        /**
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60.0): iterable
        {
            if ($queue === '' || $limit < 1 || $visibilitySeconds <= 0.0) {
                return [];
            }

            return [
                Reservation::undecodable(
                    $this->receipt,
                    $queue,
                    new DecodeFailure('raw', JsonException::class, 'invalid'),
                    1,
                    'poison-message',
                ),
            ];
        }

        #[\Override]
        public function reject(Reservation $reservation): void {}

        #[\Override]
        public function release(Reservation $reservation, float $delaySeconds = 0.0): void {}

        #[\Override]
        public function size(string $queue): int
        {
            return $queue === 'provider' ? 0 : 1;
        }
    };
    $failures = new InMemoryFailureStore();
    $consumer = new Consumer(
        $receiver,
        new HandlerInvoker(new HandlerMap([])),
        new ExponentialRetryStrategy(),
        $failures,
        $clock,
    );

    $consumer->run(queue: 'provider');
    $failure = $failures->all()[0];

    expect($failure->id)->toBe('poison-message')
        ->and(strlen($failure->id))->toBeLessThanOrEqual(191)
        ->and($failure->payload)->toBe('raw');
})->with([
    'oversized' => str_repeat('r', 2_000),
    'control character' => "unsafe\nreceipt",
]);

test('decoded failures without a message stamp retain stable reservation identity', function (string $receipt): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $receiver = new class($receipt) implements Receiver {
        public function __construct(private readonly string $receipt) {}

        #[\Override]
        public function acknowledge(Reservation $reservation): void {}

        /**
         * @throws \InvalidArgumentException
         */
        #[\Override]
        public function receive(string $queue, int $limit = 1, float $visibilitySeconds = 60): iterable
        {
            if ($limit < 1 || $visibilitySeconds <= 0) {
                return [];
            }

            return [Reservation::decoded(
                $this->receipt,
                $queue,
                new Envelope(new TestCommand('missing-handler')),
                1,
                'transport-correlation',
            )];
        }

        #[\Override]
        public function reject(Reservation $reservation): void {}

        #[\Override]
        public function release(Reservation $reservation, float $delaySeconds = 0): void {}

        #[\Override]
        public function size(string $queue): int
        {
            return $queue === 'provider' ? 0 : 1;
        }
    };
    $failures = new InMemoryFailureStore();
    (new Consumer(
        $receiver,
        new HandlerInvoker(new HandlerMap([])),
        new ExponentialRetryStrategy(),
        $failures,
        $clock,
    ))->run('provider');

    $failure = $failures->all()[0];
    expect($failure->id)->toBe('transport-correlation')
        ->and($failure->envelope?->last(MessageIdStamp::class)?->id)->toBe('transport-correlation');
})->with(["provider\nreceipt", str_repeat('r', 2_000)]);
