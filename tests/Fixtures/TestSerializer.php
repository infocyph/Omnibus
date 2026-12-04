<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Tests\Fixtures;

use Infocyph\Omnibus\Serialization\CallbackMessageCodec;
use Infocyph\Omnibus\Serialization\CoreStampCodecs;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\MessageCodecRegistry;
use Infocyph\Omnibus\Serialization\StampCodecRegistry;

final class TestSerializer
{
    /**
     * @param array<array-key, mixed> $data
     * @throws \UnexpectedValueException
     */
    public static function stringField(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        if (!is_string($value)) {
            throw new \UnexpectedValueException('Expected string fixture field: ' . $key);
        }

        return $value;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function make(): JsonEnvelopeSerializer
    {
        return new JsonEnvelopeSerializer(
            new MessageCodecRegistry([
                new CallbackMessageCodec(
                    'test.command.v1',
                    TestCommand::class,
                    static fn(TestCommand $message): array => ['value' => $message->value],
                    static fn(array $data): TestCommand => new TestCommand(self::stringField($data, 'value')),
                ),
            ]),
            new StampCodecRegistry(CoreStampCodecs::all()),
        );
    }
}
