<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Broadcasting;

use Infocyph\Omnibus\Internal\JsonValue;

final readonly class Broadcast
{
    private const int DEFAULT_MAXIMUM_PAYLOAD_BYTES = 262_144;

    /**
     * @param list<Channel> $channels
     * @param array<string, mixed> $payload
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     * @throws \LengthException When the broadcast exceeds its byte limit.
     */
    public function __construct(
        public string $event,
        public array $channels,
        public array $payload,
        int $maximumPayloadBytes = self::DEFAULT_MAXIMUM_PAYLOAD_BYTES,
    ) {
        if (
            $event === ''
            || strlen($event) > 200
            || preg_match('/[\x00-\x1F\x7F]/D', $event) === 1
            || $channels === []
            || count($channels) > 1_000
            || $maximumPayloadBytes < 1
        ) {
            throw new \InvalidArgumentException('A broadcast requires an event and at least one channel.');
        }
        foreach ($channels as $channel) {
            self::validateChannel($channel);
        }

        try {
            JsonValue::assert($payload, 0, 64);
            $encoded = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                64,
            );
        } catch (\JsonException|\UnexpectedValueException $failure) {
            throw new \InvalidArgumentException(
                'Broadcast payload must be bounded JSON-compatible data.',
                previous: $failure,
            );
        }
        if (strlen($encoded) > $maximumPayloadBytes) {
            throw new \LengthException('Broadcast payload exceeds the configured byte limit.');
        }
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     */
    private static function validateChannel(mixed $channel): void
    {
        if (!$channel instanceof Channel) {
            throw new \InvalidArgumentException('Broadcast channels must be Channel values.');
        }
    }
}
