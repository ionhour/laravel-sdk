<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

/** Shared redaction helpers for declaration logs and output. */
final class Redact
{
    public const SLUG_PATTERN = '/^[a-z0-9_-]{1,64}$/D';

    /** A valid slug in full; an invalid one may be a key, so only a prefix. */
    public static function slug(string $slug): string
    {
        if (preg_match(self::SLUG_PATTERN, $slug) === 1) {
            return $slug;
        }

        return self::prefix($slug).' (invalid slug)';
    }

    /** At most 8 characters and never more than half of a secret. */
    public static function prefix(string $secret): string
    {
        return substr($secret, 0, min(8, intdiv(strlen($secret), 2))).'…';
    }

    /** Replace every occurrence of each secret with its prefix. */
    public static function scrub(string $message, ?string ...$secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== null && $secret !== '') {
                $message = str_replace([$secret, rawurlencode($secret)], self::prefix($secret), $message);
            }
        }

        return $message;
    }
}
