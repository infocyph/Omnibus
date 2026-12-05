<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Serialization;

use Infocyph\Omnibus\Internal\JsonValue;

/**
 * @template T of object
 */
final readonly class CallbackMessageCodec implements MessageCodec
{
    private \Closure $decoder;

    private \Closure $encoder;

    /**
     * @param class-string<T> $messageType
     * @param callable(T): array<string, mixed> $encoder
     * @param callable(array<string, mixed>): object $decoder
     * @throws \InvalidArgumentException When the alias or concrete message class is invalid.
     */
    public function __construct(
        private string $name,
        private string $messageType,
        callable $encoder,
        callable $decoder,
    ) {
        if (
            $name === ''
            || strlen($name) > 200
            || preg_match('/[\x00-\x1F\x7F]/u', $name) !== 0
        ) {
            throw new \InvalidArgumentException(
                'Message codec aliases must contain between 1 and 200 UTF-8 bytes without ASCII control characters.',
            );
        }
        if (!class_exists($messageType) || !new \ReflectionClass($messageType)->isInstantiable()) {
            throw new \InvalidArgumentException(sprintf(
                'Message codec type "%s" must be a concrete loadable class.',
                $messageType,
            ));
        }
        $this->encoder = $encoder(...);
        $this->decoder = $decoder(...);
    }

    #[\Override]
    public function alias(): string
    {
        return $this->name;
    }

    /**
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     * @throws \Throwable Propagated by a registered codec or caller callback.
     */
    #[\Override]
    public function decode(array $payload): object
    {
        $message = ($this->decoder)($payload);
        if (!$message instanceof $this->messageType) {
            throw new \UnexpectedValueException(
                sprintf('Codec "%s" decoded an unexpected message type.', $this->name),
            );
        }

        return $message;
    }

    /**
     * @throws \InvalidArgumentException When the message type does not match the codec.
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     * @throws \Throwable Propagated by a registered codec or caller callback.
     */
    #[\Override]
    public function encode(object $message): array
    {
        if (!$message instanceof $this->messageType) {
            throw new \InvalidArgumentException(
                sprintf('Codec "%s" cannot encode "%s".', $this->name, $message::class),
            );
        }

        return self::validatePayload(($this->encoder)($message), $this->name);
    }

    /** @return class-string<T> */
    #[\Override]
    public function type(): string
    {
        return $this->messageType;
    }

    /**
     * @param array<mixed, mixed> $payload
     * @return array<string, mixed>
     * @throws \UnexpectedValueException When backend or codec data violates its expected shape.
     */
    private static function validatePayload(array $payload, string $name): array
    {
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                throw new \UnexpectedValueException(sprintf(
                    'Codec "%s" must encode a string-keyed message map.',
                    $name,
                ));
            }
            JsonValue::assert($value, 1, 512);
        }

        try {
            if (json_encode($payload, 0, 512) === false) {
                throw new \JsonException(json_last_error_msg(), json_last_error());
            }
        } catch (\JsonException $failure) {
            throw new \UnexpectedValueException(
                sprintf('Codec "%s" must encode bounded JSON-compatible data.', $name),
                previous: $failure,
            );
        }

        /** @var array<string, mixed> $payload Every key was checked above. */
        return $payload;
    }
}
