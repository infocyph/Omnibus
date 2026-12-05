<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use DateTimeImmutable;
use Infocyph\Omnibus\Consumer\ConsumerResult;
use Infocyph\Omnibus\Envelope\BatchStamp;
use Infocyph\Omnibus\Envelope\ChainStamp;
use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Envelope\RouteStamp;
use Infocyph\Omnibus\Failure\FailedMessage;
use Infocyph\Omnibus\Failure\FailureInput;
use Infocyph\Omnibus\Integration\Broker\BrokerDelivery;
use Infocyph\Omnibus\Internal\Time;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Serialization\DecodeFailure;
use Infocyph\Omnibus\Testing\RecordingSender;
use Infocyph\Omnibus\Tests\Fixtures\FrozenClock;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\QueueName;
use Infocyph\Omnibus\Transport\Reservation;
use Infocyph\Omnibus\Transport\ReservationReceipt;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Omnibus\Workflow\InMemoryWorkflowStore;
use Infocyph\Omnibus\Workflow\WorkflowItem;
use Infocyph\Omnibus\Workflow\WorkflowState;
use Infocyph\Omnibus\Workflow\WorkflowStatus;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;

test('queue names are bounded consistently at public boundaries', function (): void {
    QueueName::assert('billing.high-priority');

    foreach (['', str_repeat('q', 192), "queue\nname", "queue\xFF"] as $invalid) {
        expect(fn() => QueueName::assert($invalid))->toThrow(InvalidArgumentException::class);
        expect(fn() => new Route('sync', $invalid))->toThrow(InvalidArgumentException::class);
    }
});

test('durations reject overflow before timestamp arithmetic', function (): void {
    expect(Time::duration(1.25))->toBe(1_250_000)
        ->and(fn() => Time::duration(INF))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => Time::duration((float) PHP_INT_MAX, 1))
        ->toThrow(InvalidArgumentException::class)
        ->and(Time::add(PHP_INT_MAX - 1, 0.000001))->toBe(PHP_INT_MAX)
        ->and(fn() => Time::add(PHP_INT_MAX - 1, 0.000002))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => Time::duration(-(float) PHP_INT_MIN / 1_000_000.0))
        ->toThrow(InvalidArgumentException::class);
    // Large integer limits are rounded when expressed as floating-point seconds.
    $remaining = PHP_INT_MAX - 2_048;
    $seconds = (float) $remaining / 1_000_000.0;
    try {
        $duration = Time::duration($seconds, 2_048);
        expect($duration)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($remaining);
    } catch (InvalidArgumentException) {
        // A rounded value outside the representable range must be rejected.
        expect(round($seconds * 1_000_000.0))->toBeGreaterThanOrEqual((float) $remaining);
    }
});

test('reservation result failure and workflow invariants reject corrupt state', function (): void {
    expect(fn() => Reservation::decoded('', 'work', new Envelope(new TestCommand('x')), 1, 'message-id'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new ConsumerResult(2, 1, 0, 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => FailedMessage::undecodable(
            str_repeat('i', 192),
            'work',
            'raw',
            1,
            new DateTimeImmutable(),
            RuntimeException::class,
            'reason',
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new WorkflowState(
            'id',
            'batch',
            WorkflowStatus::Completed,
            1,
            1,
            1,
            0,
        ))->toThrow(InvalidArgumentException::class);
});

test('serialized identifiers and receipts are bounded before decoding', function (): void {
    expect(fn() => new \Infocyph\Omnibus\Envelope\MessageIdStamp(str_repeat('m', 192)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new \Infocyph\Omnibus\Envelope\RouteStamp("sync\n", 'work'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => ReservationReceipt::decode(str_repeat('x', 1_025)))
        ->toThrow(\Infocyph\Omnibus\Transport\InvalidReservation::class)
        ->and(fn() => ReservationReceipt::encode(str_repeat('i', 513), 'token'))
        ->toThrow(InvalidArgumentException::class);
});

test('timestamp conversion preserves exact integer microseconds', function (): void {
    $date = new DateTimeImmutable('2026-01-01T00:00:00.123456+00:00');
    expect(Time::fromDate($date))->toBe(1_767_225_600_123_456)
        ->and(Time::toDate(Time::fromDate($date))->format('U.u'))->toBe($date->format('U.u'))
        ->and(Time::fromDate(Time::toDate(PHP_INT_MAX)))->toBe(PHP_INT_MAX);
    $overflow = new DateTimeImmutable('@' . intdiv(PHP_INT_MAX, 1_000_000) . '.999999');
    expect(fn() => Time::fromDate($overflow))->toThrow(InvalidArgumentException::class);
});

test('receipt encoding and decoding enforce the same component and wire bounds', function (): void {
    $id = str_repeat('i', 512);
    $token = str_repeat('t', 249);
    $receipt = ReservationReceipt::encode($id, $token);

    expect(strlen($receipt))->toBe(1_024)
        ->and(ReservationReceipt::decode($receipt))->toBe([$id, $token])
        ->and(fn() => ReservationReceipt::encode($id, $token . 't'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => ReservationReceipt::encode(str_repeat('i', 512), str_repeat('t', 512)))
        ->toThrow(InvalidArgumentException::class);

    $oversizedComponent = rtrim(strtr(base64_encode(json_encode([str_repeat('i', 513), 'token'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    expect(fn() => ReservationReceipt::decode($oversizedComponent))
        ->toThrow(\Infocyph\Omnibus\Transport\InvalidReservation::class);
});

test('text identities reject malformed UTF-8 without changing opaque receipt bytes', function (): void {
    $id = 'message-é';
    $queue = 'queue-é';
    $receipt = "\xFF\0receipt";
    $payload = 'raw';
    $invalid = "message-\xFF";
    $failure = new DecodeFailure($payload, RuntimeException::class, 'reason');
    QueueName::assert($queue);
    expect((new MessageIdStamp($id))->id)->toBe($id)
        ->and((new BrokerDelivery($receipt, $id, $payload, 1))->receipt)->toBe($receipt)
        ->and(Reservation::undecodable($receipt, $queue, $failure, 1, $id)->messageId)->toBe($id)
        ->and(FailureInput::id($id, $queue, $receipt))->toBe($id)
        ->and(FailureInput::id($invalid, $queue, $receipt))->toBe('receipt-' . hash('sha256', $queue . "\0" . $receipt))
        ->and(fn() => new MessageIdStamp($invalid))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new BrokerDelivery($receipt, $invalid, $payload, 1))->toThrow(InvalidArgumentException::class)
        ->and(fn() => Reservation::undecodable($receipt, $queue, $failure, 1, $invalid))->toThrow(InvalidArgumentException::class)
        ->and(fn() => FailedMessage::undecodable(
            $invalid,
            $queue,
            $payload,
            1,
            new DateTimeImmutable(),
            RuntimeException::class,
            'reason',
        ))->toThrow(InvalidArgumentException::class);
});

test('workflow and transport text identities reject malformed UTF-8 and control bytes', function (string $invalid): void {
    $envelope = new Envelope(new TestCommand('work'));
    $store = new InMemoryWorkflowStore();
    expect(fn() => new BatchStamp($invalid, 'item', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new ChainStamp('workflow', $invalid, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new WorkflowItem($invalid, 'item', 0, 'work', $envelope))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new WorkflowState($invalid, 'batch', WorkflowStatus::Pending, 1, 0, 0, 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $store->createBatch($invalid, [$envelope], 'work'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Route($invalid))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new RouteStamp($invalid, 'work'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new TransportRegistry([$invalid => new RecordingSender()]))->toThrow(InvalidArgumentException::class);
})->with(["invalid-\xFF", "invalid\0name", "invalid\nname"]);

test('valid multibyte workflow and transport identities remain usable', function (): void {
    $id = 'workflow-é';
    $name = 'transport-é';
    $store = new InMemoryWorkflowStore();
    $store->createChain($id, [new Envelope(new TestCommand('work'))], 'work');
    $sender = new RecordingSender();
    expect($store->find($id)?->id)->toBe($id)
        ->and((new Route($name))->transport)->toBe($name)
        ->and((new TransportRegistry([$name => $sender]))->get($name))->toBe($sender);
});

test('in-memory release preserves reservation ownership when the clock fails', function (): void {
    $clock = new class implements ClockInterface {
        public bool $unavailable = false;

        /** @throws RuntimeException */
        #[\Override]
        public function now(): DateTimeImmutable
        {
            if ($this->unavailable) {
                throw new RuntimeException('Clock unavailable.');
            }

            return new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        }
    };
    $transport = new InMemoryTransport($clock);
    $sent = $transport->send(new Envelope(new TestCommand('retry')), 'work');
    $reservation = [...$transport->receive('work')][0];
    $clock->unavailable = true;

    expect(fn() => $transport->release($reservation))->toThrow(RuntimeException::class, 'Clock unavailable.');

    $clock->unavailable = false;
    $transport->release($reservation);
    $redelivery = [...$transport->receive('work')][0];

    expect($redelivery->messageId)->toBe($sent->last(MessageIdStamp::class)?->id)
        ->and($redelivery->attempt)->toBe(2);
    $transport->acknowledge($redelivery);
    expect($transport->size('work'))->toBe(0);
});

test('bounded memory reservations preserve delayed and unselected queue entries', function (): void {
    $clock = new FrozenClock(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    $transport = new InMemoryTransport($clock);
    $delayed = $transport->send(new Envelope(new TestCommand('delayed'), [new DelayStamp(10)]), 'work');
    $first = $transport->send(new Envelope(new TestCommand('first')), 'work');
    $second = $transport->send(new Envelope(new TestCommand('second')), 'work');

    $delivery = [...$transport->receive('work', 1, 5.0)][0];
    expect($delivery->messageId)->toBe($first->last(MessageIdStamp::class)?->id)
        ->and($transport->size('work'))->toBe(1);

    $next = [...$transport->receive('work')][0];
    expect($next->messageId)->toBe($second->last(MessageIdStamp::class)?->id);
    $transport->acknowledge($next);

    $clock->advance('+10 seconds');
    $rest = [...$transport->receive('work', 2)];
    expect($rest)->toHaveCount(2)
        ->and($rest[0]->messageId)->toBe($delayed->last(MessageIdStamp::class)?->id)
        ->and($rest[1]->messageId)->toBe($delivery->messageId)
        ->and($rest[1]->attempt)->toBe(2);

    foreach ($rest as $reservation) {
        $transport->acknowledge($reservation);
    }
    expect($transport->size('work'))->toBe(0);
});
