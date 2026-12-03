<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Infers `every` from a cron expression as the max gap between consecutive
 * fires over a 14-day lookahead, in its time zone. Port of the NestJS
 * `cron-gap.ts`: an exact walk up to 500 fires, then 15-minute sampling with a
 * bisect back to the exact predecessor fire, so a business-hours cron reports
 * its weekend gap.
 */
final class CronInterval
{
    public const LOOKAHEAD_SECONDS = 14 * 86400;

    /** Above this the job is not ensured (the server max interval). */
    public const MAX_SECONDS = 7 * 86400;

    private const EXACT_FIRE_CAP = 500;

    private const SAMPLE_STEP_SECONDS = 15 * 60;

    /** Max gap in seconds, or null when the expression is unusable. */
    public static function maxGapSeconds(string $expression, DateTimeZone|string|null $timezone, ?int $startTs = null): ?int
    {
        try {
            $cron = new CronExpression($expression);
            $tz = $timezone instanceof DateTimeZone ? $timezone : new DateTimeZone($timezone ?? 'UTC');
        } catch (Throwable) {
            return null;
        }
        $nextFrom = static function (int $ts) use ($cron, $tz): int {
            $at = (new DateTimeImmutable('@'.$ts))->setTimezone($tz);

            return $cron->getNextRunDate($at, 0, false, $tz->getName())->getTimestamp();
        };

        try {
            return self::maxGap($nextFrom, $startTs ?? time());
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  callable(int): int  $nextFrom  first fire strictly after the argument */
    private static function maxGap(callable $nextFrom, int $start): int
    {
        $end = $start + self::LOOKAHEAD_SECONDS;
        $previous = $nextFrom($start);
        $max = 0;
        for ($fires = 1; $fires < self::EXACT_FIRE_CAP; $fires++) {
            $next = $nextFrom($previous);
            $max = max($max, $next - $previous);
            $previous = $next;
            if ($next > $end) {
                return $max;
            }
        }

        return self::sampledMax($nextFrom, $previous, $end, $max);
    }

    /** @param  callable(int): int  $nextFrom */
    private static function sampledMax(callable $nextFrom, int $from, int $end, int $max): int
    {
        $lastNext = $from;
        for ($t = $from + self::SAMPLE_STEP_SECONDS; $t < $end; $t += self::SAMPLE_STEP_SECONDS) {
            $next = $nextFrom($t);
            if ($next !== $lastNext) {
                if ($next - $t > $max) {
                    $max = max($max, $next - self::predecessor($nextFrom, $lastNext, $t, $next));
                }
                $lastNext = $next;
            }
        }

        return $max;
    }

    /** The last fire before `$fire`, searched in [$lo, $hi] where nextFrom($hi) === $fire. */
    private static function predecessor(callable $nextFrom, int $lo, int $hi, int $fire): int
    {
        if ($nextFrom($lo) === $fire) {
            return $lo;
        }
        $below = $lo;
        $above = $hi;
        while ($above - $below > 1) {
            $mid = $below + intdiv($above - $below, 2);
            if ($nextFrom($mid) === $fire) {
                $above = $mid;
            } else {
                $below = $mid;
            }
        }

        return $nextFrom($below);
    }
}
