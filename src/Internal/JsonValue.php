<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Internal;

/** @internal Shared JSON value boundary for message codecs and broadcasts. */
final class JsonValue
{
    /** @throws \UnexpectedValueException */
    public static function assert(mixed $value, int $depth, int $maximumDepth): void
    {
        if (
            $value === null
            || is_bool($value)
            || is_int($value)
            || is_string($value)
            || (is_float($value) && is_finite($value))
        ) {
            return;
        }
        if (!is_array($value) || $depth >= $maximumDepth) {
            throw new \UnexpectedValueException('Payload must contain bounded JSON-compatible values.');
        }

        $list = array_is_list($value);
        /** @var mixed $item */
        foreach ($value as $key => $item) {
            if (!$list && !is_string($key)) {
                throw new \UnexpectedValueException('JSON payload maps must use string keys.');
            }
            self::assert($item, $depth + 1, $maximumDepth);
        }
    }
}
