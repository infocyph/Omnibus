<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Internal;

final class Time
{
    private const int MICROS_PER_SECOND = 1_000_000;

    private function __construct() {}

    /** @throws \InvalidArgumentException When the timestamp or duration exceeds supported bounds. */
    public static function add(int $timestamp, float $seconds): int
    {
        return $timestamp + self::duration($seconds, $timestamp);
    }

    /** @throws \InvalidArgumentException When the timestamp or duration exceeds supported bounds. */
    public static function duration(float $seconds, int $base = 0): int
    {
        if (!is_finite($seconds) || $seconds < 0.0 || $base < 0) {
            throw new \InvalidArgumentException(
                'Duration and timestamp base must be finite and non-negative.',
            );
        }

        $remaining = PHP_INT_MAX - $base;
        $maximum = $remaining / self::MICROS_PER_SECOND;
        if ($seconds > $maximum) {
            throw new \InvalidArgumentException('Duration exceeds the supported timestamp range.');
        }

        $rounded = round($seconds * (float) self::MICROS_PER_SECOND);
        if ($rounded >= -(float) PHP_INT_MIN) {
            throw new \InvalidArgumentException('Duration exceeds the supported timestamp range.');
        }
        $duration = (int) $rounded;
        if ($duration > $remaining) {
            throw new \InvalidArgumentException('Duration exceeds the supported timestamp range.');
        }

        return $duration;
    }

    /** @throws \InvalidArgumentException When the timestamp or duration exceeds supported bounds. */
    public static function fromDate(\DateTimeImmutable $date): int
    {
        $seconds = (int) $date->format('U');
        if ($seconds < 0) {
            throw new \InvalidArgumentException('Date is outside the supported timestamp range.');
        }

        $micros = (int) $date->format('u');
        if ($seconds > intdiv(PHP_INT_MAX - $micros, self::MICROS_PER_SECOND)) {
            throw new \InvalidArgumentException('Date is outside the supported timestamp range.');
        }

        return $seconds * self::MICROS_PER_SECOND + $micros;
    }

    /**
     * @throws \InvalidArgumentException When the timestamp is negative.
     * @throws \UnexpectedValueException When the date cannot be represented.
     */
    public static function toDate(int $microseconds): \DateTimeImmutable
    {
        if ($microseconds < 0) {
            throw new \InvalidArgumentException('Timestamp must be non-negative.');
        }

        $seconds = intdiv($microseconds, self::MICROS_PER_SECOND);
        $remainder = $microseconds % self::MICROS_PER_SECOND;
        $date = \DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $remainder));
        if (!$date instanceof \DateTimeImmutable) {
            throw new \UnexpectedValueException('Timestamp cannot be represented as a date.');
        }

        return $date;
    }
}
