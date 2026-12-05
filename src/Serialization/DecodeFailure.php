<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Serialization;

use Infocyph\Omnibus\Failure\FailureInput;

final readonly class DecodeFailure
{
    public string $payload;

    public string $reason;

    public string $failureClass;

    public bool $truncated;

    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        string $payload,
        string $failureClass,
        string $reason,
        int $maximumPayloadBytes = 262_144,
    ) {
        if ($failureClass === '' || $maximumPayloadBytes < 1) {
            throw new \InvalidArgumentException('A decode failure requires a class and positive payload limit.');
        }

        $this->truncated = strlen($payload) > $maximumPayloadBytes;
        $this->payload = $this->truncated
            ? substr($payload, 0, $maximumPayloadBytes)
            : $payload;
        $this->failureClass = FailureInput::className($failureClass);
        $this->reason = FailureInput::reason($reason);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function fromThrowable(
        string $payload,
        \Throwable $failure,
        int $maximumPayloadBytes = 262_144,
    ): self {
        return new self(
            $payload,
            $failure::class,
            $failure->getMessage(),
            $maximumPayloadBytes,
        );
    }
}
