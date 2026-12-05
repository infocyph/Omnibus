<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Failure;

final class FailureInput
{
    public const int MAX_REASON_BYTES = 16_384;

    public static function className(string $class): string
    {
        // Anonymous class names include a NUL-delimited source path and process-local suffix.
        $anonymous = strpos($class, "@anonymous\0");
        if ($anonymous !== false) {
            $class = substr($class, 0, $anonymous + strlen('@anonymous'));
        }

        return self::reason($class);
    }

    public static function id(string $candidate, string $queue, string $receipt): string
    {
        if (
            $candidate !== ''
            && strlen($candidate) <= 191
            && preg_match('/[\x00-\x1F\x7F]/D', $candidate) !== 1
        ) {
            return $candidate;
        }

        return 'receipt-' . hash('sha256', $queue . "\0" . $receipt);
    }

    public static function reason(string $reason): string
    {
        $reason = str_replace("\0", "\u{FFFD}", substr($reason, 0, self::MAX_REASON_BYTES));
        if (preg_match('//u', $reason) !== 1) {
            try {
                $reason = self::decodedReason(json_decode(
                    json_encode($reason, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                    flags: JSON_THROW_ON_ERROR,
                ));
            } catch (\JsonException) {
                return '[Unrepresentable failure reason]';
            }
        }

        $reason = substr($reason, 0, self::MAX_REASON_BYTES);
        // A bounded UTF-8 string can end in at most three incomplete bytes.
        while (preg_match('//u', $reason) !== 1) {
            $reason = substr($reason, 0, -1);
        }

        return $reason;
    }

    private static function decodedReason(mixed $value): string
    {
        return is_string($value) ? $value : '[Unrepresentable failure reason]';
    }
}
