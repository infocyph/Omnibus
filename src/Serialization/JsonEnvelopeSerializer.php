<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Serialization;

use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Internal\JsonValue;

final readonly class JsonEnvelopeSerializer implements EnvelopeSerializer
{
    /** @var positive-int */
    private int $maximumBytes;

    /** @var int<2, 512> */
    private int $maximumDepth;

    /** @var positive-int */
    private int $maximumStamps;

    /**
     * @throws \InvalidArgumentException When configuration, queue, timing or input values are invalid.
     */
    public function __construct(
        private MessageCodecRegistry $messages,
        private StampCodecRegistry $stamps,
        int $maximumBytes = 262_144,
        int $maximumDepth = 32,
        int $maximumStamps = 64,
    ) {
        $this->maximumBytes = self::positive($maximumBytes, 'Maximum bytes');
        $this->maximumDepth = self::depth($maximumDepth);
        $this->maximumStamps = self::positive($maximumStamps, 'Maximum stamps');
    }

    /**
     * @throws \LengthException When the envelope exceeds configured bounds.
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     * @throws \JsonException When JSON encoding or decoding fails.
     * @throws \Throwable Propagated by a registered codec or caller callback.
     */
    #[\Override]
    public function decode(string $payload): Envelope
    {
        if ($payload === '' || strlen($payload) > $this->maximumBytes) {
            throw new \LengthException('Envelope payload is empty or exceeds the configured limit.');
        }

        $decoded = json_decode($payload, true, $this->maximumDepth, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || ($decoded['version'] ?? null) !== 1) {
            throw new \UnexpectedValueException('Unsupported or malformed envelope version.');
        }

        $message = self::stringMap($decoded['message'] ?? null, 'message');
        $stamps = $decoded['stamps'] ?? null;
        if (
            !is_array($stamps)
            || !array_is_list($stamps)
            || count($stamps) > $this->maximumStamps
        ) {
            throw new \UnexpectedValueException('Malformed envelope payload.');
        }

        $messageType = self::string($message, 'type');
        $messageData = self::stringMap($message['data'] ?? null, 'message.data');
        $decodedStamps = [];
        foreach ($stamps as $stamp) {
            $stamp = self::stringMap($stamp, 'stamp');
            $stampType = self::string($stamp, 'type');
            $stampData = self::scalarMap($stamp['data'] ?? null, 'stamp.data');
            $decodedStamps[] = $this->stamps
                ->forAlias($stampType)
                ->decode($stampData);
        }

        return new Envelope(
            $this->messages->forAlias($messageType)->decode($messageData),
            $decodedStamps,
        );
    }

    /**
     * @throws \LengthException When the envelope exceeds configured bounds.
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     * @throws \JsonException When JSON encoding or decoding fails.
     * @throws \Throwable Propagated by a registered codec or caller callback.
     */
    #[\Override]
    public function encode(Envelope $envelope): string
    {
        $messageCodec = $this->messages->forMessage($envelope->message);
        $messageData = self::stringMap(
            $messageCodec->encode($envelope->message),
            'message.data',
        );
        if (!$messageCodec instanceof CallbackMessageCodec) {
            JsonValue::assert($messageData, 0, 512);
        }
        $encodedStamps = [];
        foreach ($envelope->stamps() as $stamp) {
            if (count($encodedStamps) >= $this->maximumStamps) {
                throw new \LengthException('Envelope stamp limit exceeded.');
            }
            $codec = $this->stamps->forStamp($stamp);
            $encodedStamps[] = [
                'type' => $codec->alias(),
                'data' => self::scalarMap($codec->encode($stamp), 'stamp.data'),
            ];
        }

        $payload = json_encode(
            [
                'version' => 1,
                'message' => [
                    'type' => $messageCodec->alias(),
                    'data' => $messageData,
                ],
                'stamps' => $encodedStamps,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            // PHP decoding requires the depth limit to exceed the wire's container depth.
            $this->maximumDepth - 1,
        );
        if (strlen($payload) > $this->maximumBytes) {
            throw new \LengthException('Encoded envelope exceeds the configured payload limit.');
        }

        return $payload;
    }

    /**
     * @return int<2, 512>
     * @throws \InvalidArgumentException When configuration, queue, timing or input values are invalid.
     */
    private static function depth(int $value): int
    {
        if ($value < 2 || $value > 512) {
            throw new \InvalidArgumentException('Maximum depth must be between 2 and 512.');
        }

        return $value;
    }

    /**
     * @return positive-int
     * @throws \InvalidArgumentException When configuration, queue, timing or input values are invalid.
     */
    private static function positive(int $value, string $field): int
    {
        if ($value < 1) {
            throw new \InvalidArgumentException(sprintf('%s must be positive.', $field));
        }

        return $value;
    }

    /**
     * @return array<string, bool|float|int|string|null>
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     */
    private static function scalarMap(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException(sprintf('Envelope field "%s" must be an object.', $field));
        }
        $values = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    sprintf('Envelope field "%s" must have string keys.', $field),
                );
            }
            if (
                !is_bool($item)
                && !is_float($item)
                && !is_int($item)
                && !is_string($item)
                && $item !== null
            ) {
                throw new \UnexpectedValueException(
                    sprintf('Envelope field "%s" must contain only scalar values.', $field),
                );
            }
            if (is_float($item) && !is_finite($item)) {
                throw new \UnexpectedValueException(
                    sprintf('Envelope field "%s" must contain only finite floats.', $field),
                );
            }
            $values[$key] = $item;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $data
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException(sprintf('Envelope field "%s" must be a string.', $key));
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     */
    private static function stringMap(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException(sprintf('Envelope field "%s" must be an object.', $field));
        }
        $resolved = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(
                    sprintf('Envelope field "%s" must have string keys.', $field),
                );
            }
            $resolved[$key] = $item;
        }

        return $resolved;
    }
}
