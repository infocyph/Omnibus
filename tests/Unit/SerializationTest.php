<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Unit;

use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Envelope\ChainStamp;
use Infocyph\Omnibus\Envelope\MessageIdStamp;
use Infocyph\Omnibus\Envelope\Stamp;
use Infocyph\Omnibus\Serialization\CallbackMessageCodec;
use Infocyph\Omnibus\Serialization\CallbackStampCodec;
use Infocyph\Omnibus\Serialization\CoreStampCodecs;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\MessageCodec;
use Infocyph\Omnibus\Serialization\MessageCodecRegistry;
use Infocyph\Omnibus\Serialization\StampCodecRegistry;
use Infocyph\Omnibus\Serialization\UnknownMessageType;
use Infocyph\Omnibus\Serialization\UnknownStampType;
use Infocyph\Omnibus\Tests\Fixtures\AbstractMessageCodecFixture;
use Infocyph\Omnibus\Tests\Fixtures\AbstractStampCodecFixture;
use Infocyph\Omnibus\Tests\Fixtures\InterfaceMessageCodecFixture;
use Infocyph\Omnibus\Tests\Fixtures\InterfaceStampCodecFixture;
use Infocyph\Omnibus\Tests\Fixtures\TestCommand;
use Infocyph\Omnibus\Tests\Fixtures\TestSerializer;
use InvalidArgumentException;
use JsonException;
use LengthException;
use ReflectionClass;
use stdClass;
use UnexpectedValueException;

/**
 * @throws \InvalidArgumentException
 */
function omnibusSerializer(): JsonEnvelopeSerializer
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

test('json serializer round trips only explicitly registered message types', function (): void {
    $serializer = omnibusSerializer();
    $payload = $serializer->encode(
        new Envelope(new TestCommand('safe'), [
            new MessageIdStamp('01ABC'),
            new ChainStamp(str_repeat('w', 26), str_repeat('i', 26), 3),
        ]),
    );
    $decoded = $serializer->decode($payload);

    expect($decoded->message)->toEqual(new TestCommand('safe'))
        ->and($decoded->last(MessageIdStamp::class)?->id)->toBe('01ABC')
        ->and($decoded->last(ChainStamp::class)?->itemId)->toBe(str_repeat('i', 26));
});

test('json serializer rejects unregistered external aliases', function (): void {
    $payload = json_encode([
        'version' => 1,
        'message' => ['type' => 'arbitrary.class', 'data' => []],
        'stamps' => [],
    ], JSON_THROW_ON_ERROR);

    expect(fn() => omnibusSerializer()->decode($payload))
        ->toThrow(UnknownMessageType::class);
});

test('json serializer enforces payload stamp and structural bounds', function (): void {
    $serializer = new JsonEnvelopeSerializer(
        new MessageCodecRegistry([
            new CallbackMessageCodec(
                'test.command.v1',
                TestCommand::class,
                static fn(TestCommand $message): array => ['value' => $message->value],
                static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
            ),
        ]),
        new StampCodecRegistry(CoreStampCodecs::all()),
        maximumBytes: 256,
        maximumStamps: 2,
    );

    expect(fn() => $serializer->decode(''))
        ->toThrow(LengthException::class)
        ->and(fn() => $serializer->decode(str_repeat('x', 257)))
        ->toThrow(LengthException::class)
        ->and(fn() => $serializer->decode('[]'))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $serializer->decode(json_encode([
            'version' => 2,
            'message' => ['type' => 'test.command.v1', 'data' => []],
            'stamps' => [],
        ], JSON_THROW_ON_ERROR)))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $serializer->encode(new Envelope(new TestCommand(str_repeat('x', 300)))))
        ->toThrow(LengthException::class)
        ->and(fn() => $serializer->encode(new Envelope(new TestCommand('many'), [
            new MessageIdStamp('one'),
            new MessageIdStamp('two'),
            new MessageIdStamp('three'),
        ])))->toThrow(LengthException::class);
});

test('json serializer rejects unknown stamp aliases and non-scalar stamp data', function (): void {
    $unknown = json_encode([
        'version' => 1,
        'message' => ['type' => 'test.command.v1', 'data' => ['value' => 'x']],
        'stamps' => [['type' => 'unknown', 'data' => []]],
    ], JSON_THROW_ON_ERROR);
    $nested = json_encode([
        'version' => 1,
        'message' => ['type' => 'test.command.v1', 'data' => ['value' => 'x']],
        'stamps' => [['type' => 'message_id', 'data' => ['id' => ['nested']]]],
    ], JSON_THROW_ON_ERROR);

    expect(fn() => omnibusSerializer()->decode($unknown))
        ->toThrow(UnknownStampType::class)
        ->and(fn() => omnibusSerializer()->decode($nested))
        ->toThrow(UnexpectedValueException::class);
});

test('codec registries reject duplicate aliases and types at construction', function (): void {
    $first = new CallbackMessageCodec(
        'duplicate',
        TestCommand::class,
        static fn(TestCommand $message): array => ['value' => $message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
    );
    $second = new CallbackMessageCodec(
        'duplicate',
        stdClass::class,
        static fn(stdClass $message): array => ['type' => $message::class],
        static fn(array $data): stdClass => (object) $data,
    );
    $sameType = new CallbackMessageCodec(
        'other',
        TestCommand::class,
        static fn(TestCommand $message): array => ['value' => $message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
    );
    $wrongDecoder = new CallbackMessageCodec(
        'wrong',
        TestCommand::class,
        static fn(TestCommand $message): array => ['value' => $message->value],
        static fn(array $data): stdClass => (object) $data,
    );

    expect(fn() => new MessageCodecRegistry([$first, $second]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new MessageCodecRegistry([$first, $sameType]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $wrongDecoder->decode([]))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => new JsonEnvelopeSerializer(
            new MessageCodecRegistry([$first]),
            new StampCodecRegistry(CoreStampCodecs::all()),
            maximumDepth: 1,
        ))->toThrow(InvalidArgumentException::class);
});

test('codec registration is concrete and encoder output is self-decodable', function (): void {
    // Exercise the runtime validation boundary with dynamically supplied, invalid encoders.
    $numericMessage = (new ReflectionClass(CallbackMessageCodec::class))->newInstance(
        'numeric',
        TestCommand::class,
        static fn(TestCommand $message): array => [$message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
    );
    $invalidStamp = (new ReflectionClass(CallbackStampCodec::class))->newInstance(
        'invalid',
        MessageIdStamp::class,
        static fn(MessageIdStamp $stamp): array => ['id' => ['nested', $stamp->id]],
        static fn(array $data): MessageIdStamp => new MessageIdStamp(TestSerializer::stringField($data, 'id')),
    );

    expect(fn() => new CallbackMessageCodec(
        'interface',
        InterfaceMessageCodecFixture::class,
        static fn(object $message): array => ['type' => $message::class],
        static fn(array $data): object => (object) $data,
    ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new CallbackMessageCodec(
            'abstract',
            AbstractMessageCodecFixture::class,
            static fn(object $message): array => ['type' => $message::class],
            static fn(array $data): object => (object) $data,
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new CallbackStampCodec(
            'interface',
            InterfaceStampCodecFixture::class,
            static fn(Stamp $stamp): array => ['type' => $stamp::class],
            static fn(array $data): Stamp => new MessageIdStamp(TestSerializer::stringField($data, 'id', 'id')),
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new CallbackStampCodec(
            'abstract',
            AbstractStampCodecFixture::class,
            static fn(Stamp $stamp): array => ['type' => $stamp::class],
            static fn(array $data): Stamp => new MessageIdStamp(TestSerializer::stringField($data, 'id', 'id')),
        ))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $numericMessage->encode(new TestCommand('numeric')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $invalidStamp->encode(new MessageIdStamp('id')))
        ->toThrow(UnexpectedValueException::class);
});

test('message codec recursively accepts only bounded JSON values', function (): void {
    $value = ['map' => ['list' => [null, true, 1, 1.5, 'value']]];
    $codec = static fn(mixed $payload): CallbackMessageCodec => new CallbackMessageCodec(
        'recursive',
        TestCommand::class,
        static fn(TestCommand $message): array => ['payload' => $payload, 'message' => $message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'message')),
    );
    $resource = fopen('php://memory', 'rb');
    $deep = 'leaf';
    for ($depth = 0; $depth < 600; $depth++) {
        $deep = ['child' => $deep];
    }

    expect($codec($value)->encode(new TestCommand('valid'))['payload'])->toBe($value)
        ->and(fn() => $codec(['nested' => new stdClass()])->encode(new TestCommand('object')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec(['nested' => $resource])->encode(new TestCommand('resource')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec(['nested' => [NAN, INF]])->encode(new TestCommand('float')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec(['nested' => [1 => 'map']])->encode(new TestCommand('key')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec($deep)->encode(new TestCommand('deep')))
        ->toThrow(UnexpectedValueException::class);

    if (is_resource($resource)) {
        fclose($resource);
    }
});


test('JSON codec rejects cyclic payloads, malformed UTF-8 and nonfinite values before serialization', function (): void {
    $cycle = [];
    $cycle['again'] = &$cycle;
    $invalidUtf8 = "\xB1";
    $codec = static fn(mixed $value, string $key = 'value'): CallbackMessageCodec => new CallbackMessageCodec(
        'adversarial',
        TestCommand::class,
        static fn(TestCommand $message): array => [$key => $value, 'message' => $message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'message', 'decoded')),
    );

    expect(fn() => $codec($cycle, 'cycle')->encode(new TestCommand('cycle')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec($invalidUtf8)->encode(new TestCommand('utf8')))
        ->toThrow(UnexpectedValueException::class)
        ->and(fn() => $codec(INF)->encode(new TestCommand('infinite')))
        ->toThrow(UnexpectedValueException::class);
});

test('JSON serializer rejects payloads over configured depth and invalid UTF-8', function (): void {
    $serializer = omnibusSerializer();
    $nested = ['value' => 'ok'];
    for ($i = 0; $i < 40; $i++) {
        $nested = ['nested' => $nested];
    }

    $deepWire = json_encode([
        'version' => 1,
        'message' => ['type' => 'test.command.v1', 'data' => $nested],
        'stamps' => [],
    ], JSON_THROW_ON_ERROR, 100);
    $invalidWire = '{"version":1,"message":{"type":"test.command.v1","data":{"value":"'
        . "\xB1" . '"}},"stamps":[]}';

    expect(fn() => $serializer->decode($deepWire))
        ->toThrow(JsonException::class)
        ->and(fn() => $serializer->decode($invalidWire))
        ->toThrow(JsonException::class);
});

test('a JSON envelope at the configured depth limit is rejected before publication', function (): void {
    $codec = new CallbackMessageCodec(
        'bounded',
        TestCommand::class,
        static fn(TestCommand $message): array => ['value' => $message->value, 'metadata' => ['ready' => true]],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
    );
    $messages = new MessageCodecRegistry([$codec]);
    $stamps = new StampCodecRegistry(CoreStampCodecs::all());
    $envelope = new Envelope(new TestCommand('ok'), [new MessageIdStamp('id')]);
    $tooShallow = new JsonEnvelopeSerializer($messages, $stamps, maximumDepth: 4);
    $roundTrip = new JsonEnvelopeSerializer($messages, $stamps, maximumDepth: 5);

    expect(fn() => $tooShallow->encode($envelope))->toThrow(JsonException::class);
    $decoded = $roundTrip->decode($roundTrip->encode($envelope));
    expect($decoded->message)->toEqual($envelope->message)
        ->and($decoded->last(MessageIdStamp::class)?->id)->toBe('id');
});

test('callback message codecs reject nested JsonSerializable objects without invoking their hooks', function (): void {
    $value = new class implements \JsonSerializable {
        public int $calls = 0;

        /** @return array{unexpected: true} */
        #[\Override]
        public function jsonSerialize(): array
        {
            $this->calls++;

            return ['unexpected' => true];
        }
    };
    $codec = new CallbackMessageCodec(
        'no-object-hooks',
        TestCommand::class,
        static fn(TestCommand $message): array => ['nested' => ['value' => $value], 'message' => $message->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'message')),
    );
    expect(fn() => $codec->encode(new TestCommand('test')))->toThrow(UnexpectedValueException::class)
        ->and($value->calls)->toBe(0);
});

test('codec aliases reject malformed text and retain valid multibyte aliases', function (): void {
    $message = static fn(string $alias): CallbackMessageCodec => new CallbackMessageCodec(
        $alias,
        TestCommand::class,
        static fn(TestCommand $value): array => ['value' => $value->value],
        static fn(array $data): TestCommand => new TestCommand(TestSerializer::stringField($data, 'value')),
    );
    $stamp = static fn(string $alias): CallbackStampCodec => new CallbackStampCodec(
        $alias,
        MessageIdStamp::class,
        static fn(MessageIdStamp $value): array => ['id' => $value->id],
        static fn(array $data): MessageIdStamp => new MessageIdStamp(TestSerializer::stringField($data, 'id')),
    );

    expect(fn() => $message("invalid\xFF"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $stamp("invalid\xFF"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $message("invalid\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $stamp("invalid\0"))->toThrow(InvalidArgumentException::class);

    $messages = new MessageCodecRegistry([$message('message-é')]);
    $stamps = new StampCodecRegistry([$stamp('stamp-é')]);
    $serializer = new JsonEnvelopeSerializer($messages, $stamps);
    $envelope = $serializer->decode($serializer->encode(new Envelope(
        new TestCommand('value'),
        [new MessageIdStamp('id')],
    )));
    expect($envelope->message)->toEqual(new TestCommand('value'))
        ->and($envelope->last(MessageIdStamp::class)?->id)->toBe('id');
});

test('custom message codecs cannot bypass the JSON value boundary', function (): void {
    $value = new class implements \JsonSerializable {
        public int $calls = 0;

        /** @return array{unexpected: true} */
        #[\Override]
        public function jsonSerialize(): array
        {
            $this->calls++;

            return ['unexpected' => true];
        }
    };
    $codec = new class($value) implements MessageCodec {
        public function __construct(private readonly object $value) {}

        #[\Override]
        public function alias(): string
        {
            return 'custom';
        }

        /** @throws UnexpectedValueException */
        #[\Override]
        public function decode(array $payload): object
        {
            return new TestCommand(TestSerializer::stringField($payload, 'message'));
        }

        /** @return array<string, mixed> */
        #[\Override]
        public function encode(object $message): array
        {
            return ['nested' => [$this->value], 'message' => $message::class];
        }

        /** @return class-string */
        #[\Override]
        public function type(): string
        {
            return TestCommand::class;
        }
    };
    $serializer = new JsonEnvelopeSerializer(
        new MessageCodecRegistry([$codec]),
        new StampCodecRegistry([]),
    );

    expect(fn() => $serializer->encode(new Envelope(new TestCommand('custom'))))
        ->toThrow(UnexpectedValueException::class)
        ->and($value->calls)->toBe(0);
});
