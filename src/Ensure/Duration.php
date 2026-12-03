<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

/**
 * Declarative durations are strings like `30s`, `5m`, `2h` or `1d`, the same
 * pattern as the Node SDK.
 */
final class Duration
{
    private const PATTERN = '/^(\d+)(s|m|h|d)$/D';

    private const UNIT_SECONDS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    /** Whole seconds, or null when the value does not match or overflows. */
    public static function toSeconds(mixed $value): ?int
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value, $match) !== 1) {
            return null;
        }
        $seconds = (float) $match[1] * self::UNIT_SECONDS[$match[2]];

        return $seconds > PHP_INT_MAX ? null : (int) $seconds;
    }
}
