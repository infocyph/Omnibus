<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Transport;

final class ReservationReceipt
{
    /**
     * @return array{string,string}
     * @throws InvalidReservation When the receipt cannot be decoded.
     */
    public static function decode(string $receipt): array
    {
        if ($receipt === '' || strlen($receipt) > 1_024) {
            throw new InvalidReservation('Malformed reservation receipt.');
        }
        $padding = (4 - strlen($receipt) % 4) % 4;
        $decoded = base64_decode(
            strtr($receipt, '-_', '+/') . str_repeat('=', $padding),
            true,
        );
        if (!is_string($decoded)) {
            throw new InvalidReservation('Malformed reservation receipt.');
        }

        try {
            $parts = json_decode($decoded, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidReservation('Malformed reservation receipt.', previous: $exception);
        }
        if (
            !is_array($parts)
            || !array_is_list($parts)
            || count($parts) !== 2
            || !is_string($parts[0])
            || $parts[0] === ''
            || strlen($parts[0]) > 512
            || !is_string($parts[1])
            || $parts[1] === ''
            || strlen($parts[1]) > 512
        ) {
            throw new InvalidReservation('Malformed reservation receipt.');
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * @throws \InvalidArgumentException When the supplied input violates supported bounds.
     * @throws \JsonException When the identifiers cannot be encoded.
     */
    public static function encode(string $id, string $token): string
    {
        if (
            $id === ''
            || strlen($id) > 512
            || $token === ''
            || strlen($token) > 512
        ) {
            throw new \InvalidArgumentException(
                'Receipt identifiers must contain between 1 and 512 bytes.',
            );
        }

        $receipt = rtrim(
            strtr(base64_encode(json_encode([$id, $token], JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
        if (strlen($receipt) > 1_024) {
            throw new \InvalidArgumentException('Encoded receipt must not exceed 1024 bytes.');
        }

        return $receipt;
    }
}
