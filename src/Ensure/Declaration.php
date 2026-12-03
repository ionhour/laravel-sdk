<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Illuminate\Console\Scheduling\Event;

/**
 * One recorded declaration. A scheduled job keeps its Event so `every` is
 * inferred lazily at sync time, whatever order the frequency methods were
 * chained in.
 */
final class Declaration
{
    /**
     * @param  'job'|'check'  $kind
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $slug,
        public readonly array $options,
        public readonly ?Event $event = null,
    ) {
    }

    /**
     * The options to upsert: explicit `every` wins, else it is inferred from
     * the event's cron expression. Returns [options, error].
     *
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    public function resolvedOptions(string $defaultTimezone): array
    {
        if ($this->kind !== 'job' || array_key_exists('every', $this->options) || $this->event === null) {
            return [$this->options, null];
        }
        $gap = CronInterval::maxGapSeconds($this->event->expression, $this->event->timezone ?? $defaultTimezone);
        if ($gap === null) {
            return [$this->options, 'every could not be inferred from the schedule; pass ["every" => "..."]'];
        }
        if ($gap > CronInterval::MAX_SECONDS) {
            return [$this->options, 'the schedule fires less often than every 7 days; jobs that rare are not ensured'];
        }

        return [[...$this->options, 'every' => max(10, $gap).'s'], null];
    }
}
