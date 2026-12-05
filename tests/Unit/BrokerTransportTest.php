<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use Infocyph\Omnibus\Envelope\DelayStamp;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Integration\AMQP\AmqpTransport;
use Infocyph\Omnibus\Integration\Broker\BrokerBackend;
use Infocyph\Omnibus\Integration\Broker\BrokerCapabilities;
use Infocyph\Omnibus\Integration\Broker\BrokerDelivery;
use Infocyph\Omnibus\Integration\Broker\BrokerTransport;
use Infocyph\Omnibus\Integration\Broker\UnsupportedBrokerCapability;
use Infocyph\Omnibus\Integration\SQS\SqsTransport;
use Infocyph\Omnibus\Serialization\CallbackEnvelopeSerializer;
use Infocyph\Omnibus\Tests\Fixtures\RecordingBrokerBackend;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use Infocyph\Omnibus\Transport\Reservation;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

test('broker transport preserves native batch and settlement boundaries', function (): void {
    $backend = new RecordingBrokerBackend(new BrokerCapabilities(true, true, false, 10));
    $serializer = TestSerializer::make();
    $transport = new AmqpTransport($backend, $serializer);
    $transport->send(
        new Envelope(new TestCommand('broker'), [new DelayStamp(2)]),
        'work',
    );
    $backend->deliveries = [
        new BrokerDelivery('delivery-1', $backend->sent[0]['id'], $backend->sent[0]['payload'], 3),
    ];

    $reservation = [...$transport->receive('work', 10)][0];
    $transport->release($reservation, 1);
    $transport->acknowledge($reservation);

    expect($backend->sent[0]['delay'])->toBe(2.0)
        ->and($reservation->attempt)->toBe(3)
        ->and($reservation->envelope()->message)->toEqual(new TestCommand('broker'))
        ->and($backend->settled)->toBe([
            'release:work:delivery-1:1.0',
            'ack:work:delivery-1',
        ]);
});

test('broker transport rejects capabilities the selected provider does not offer', function (): void {
    $backend = new RecordingBrokerBackend(new BrokerCapabilities(false, false, true, 1));
    $transport = new AmqpTransport($backend, TestSerializer::make());

    expect(fn() => $transport->send(
        new Envelope(new TestCommand('delayed'), [new DelayStamp(1)]),
        'work',
    ))->toThrow(UnsupportedBrokerCapability::class)
        ->and(fn() => [...$transport->receive('work', 2)])
        ->toThrow(InvalidArgumentException::class);
});

test('broker transport rejects provider over-delivery and invalid yielded values', function (mixed $delivery): void {
    if (PHP_SAPI !== 'cli') {
        throw new \RuntimeException('Broker fixture requires the CLI test runner.');
    }
    $backend = $this->createStub(BrokerBackend::class);
    $backend->method('capabilities')->willReturn(new BrokerCapabilities(true, true, false, 10));
    $backend->method('receive')->willReturn([$delivery, $delivery]);
    $transport = new BrokerTransport($backend, TestSerializer::make());

    expect(fn() => [...$transport->receive('work', 1)])
        ->toThrow(UnexpectedValueException::class);
})->with([
    'over delivery' => new BrokerDelivery('receipt', 'message-id', '{}', 1),
    'wrong value type' => 'not-a-delivery',
]);

test('broker delivery identity is authoritative and conflicting payloads become poison', function (string $provider): void {
    $backend = new RecordingBrokerBackend(new BrokerCapabilities(true, true, false, 10));
    $serializer = TestSerializer::make();
    $transport = $provider === 'amqp'
        ? new AmqpTransport($backend, $serializer)
        : new SqsTransport($backend, $serializer);
    $backend->deliveries = [
        new BrokerDelivery('missing', 'stable-1', $serializer->encode(new Envelope(new TestCommand('missing'))), 2),
        new BrokerDelivery('matching', 'stable-2', $serializer->encode(new Envelope(new TestCommand('matching'), [new MessageIdStamp('stable-2')])), 3),
        new BrokerDelivery('conflict', 'stable-3', $serializer->encode(new Envelope(new TestCommand('conflict'), [new MessageIdStamp('other')])), 4),
    ];

    $reservations = [...$transport->receive('work', 3)];
    expect($reservations)->toHaveCount(3)
        ->and($reservations[0]->envelope()->last(MessageIdStamp::class)?->id)->toBe('stable-1')
        ->and($reservations[1]->envelope()->last(MessageIdStamp::class)?->id)->toBe('stable-2')
        ->and($reservations[2]->messageId)->toBe('stable-3')
        ->and($reservations[2]->decodingFailure()?->failureClass)->toBe(InvalidArgumentException::class)
        ->and($reservations[2]->attempt)->toBe(4);
    $transport->reject($reservations[2]);
    expect($backend->settled)->toBe(['reject:work:conflict']);
})->with(['amqp', 'sqs']);

test('broker delivery enforces the reservation receipt bound', function (): void {
    $receipt = str_repeat('r', 4_096);
    expect((new BrokerDelivery($receipt, 'id', '{}', 1))->receipt)->toBe($receipt)
        ->and(fn() => new BrokerDelivery(str_repeat('r', 4_097), 'id', '{}', 1))
        ->toThrow(InvalidArgumentException::class);
});

test('broker uncertainty propagates without automatic publication or settlement replay', function (string $operation): void {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Broker fixture requires the CLI test runner.');
    }
    $backend = $this->createMock(BrokerBackend::class);
    $backend->method('capabilities')->willReturn(new BrokerCapabilities(true, true, false, 10));
    $failure = new RuntimeException('Provider outcome is unknown.');
    foreach (['send', 'acknowledge', 'release', 'reject'] as $method) {
        if ($method === $operation) {
            $backend->expects($this->once())->method($method)->willThrowException($failure);
        } else {
            $backend->expects($this->never())->method($method);
        }
    }
    $transport = new BrokerTransport($backend, TestSerializer::make());
    $envelope = new Envelope(new TestCommand('uncertain'), [new MessageIdStamp('stable-uncertain')]);
    $reservation = Reservation::decoded('opaque-receipt', 'work', $envelope, 2, 'stable-uncertain');

    try {
        switch ($operation) {
            case 'send':
                $transport->send($envelope, 'work');
                break;
            case 'acknowledge':
                $transport->acknowledge($reservation);
                break;
            case 'release':
                $transport->release($reservation, 1.0);
                break;
            case 'reject':
                $transport->reject($reservation);
                break;
            default:
                throw new InvalidArgumentException('Unknown operation.');
        }
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($failure);

        return;
    }

    throw new RuntimeException('Expected uncertain provider failure to propagate.');
})->with(['send', 'acknowledge', 'release', 'reject']);

test('unsupported delayed settlement leaves the provider receipt untouched', function (): void {
    $backend = new RecordingBrokerBackend(new BrokerCapabilities(false, false, true, 1));
    $transport = new SqsTransport($backend, TestSerializer::make());
    $reservation = Reservation::decoded('receipt', 'work', new Envelope(new TestCommand('delay')), 1, 'stable-id');

    expect(fn() => $transport->release($reservation, 1.0))->toThrow(UnsupportedBrokerCapability::class)
        ->and($backend->settled)->toBe([])
        ->and($backend->sent)->toBe([]);
});

test('broker decode cancellation propagates without settling the native receipt', function (): void {
    $failure = new CancelledException(CancellationReason::HOST_CANCELLED);
    $serializer = TestSerializer::make();
    $cancelled = new CallbackEnvelopeSerializer(
        static fn(): never => throw $failure,
        $serializer->encode(...),
    );
    $backend = new RecordingBrokerBackend(new BrokerCapabilities(true, true, false, 10));
    $backend->deliveries = [new BrokerDelivery('native-receipt', 'stable-id', 'raw', 1)];
    $transport = new BrokerTransport($backend, $cancelled);

    expect(fn() => [...$transport->receive('work')])->toThrow(CancelledException::class)
        ->and($backend->settled)->toBe([])
        ->and($backend->sent)->toBe([]);
});
