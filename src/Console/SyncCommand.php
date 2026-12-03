<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Ionhour\Laravel\Ensure\DeclarationRegistry;
use Ionhour\Laravel\Ensure\Synchronizer;

/**
 * `php artisan ionhour:sync`, run at deploy: upserts every job declared with
 * `->monitoredByIonhour()` and every check in `ionhour.checks`, then caches
 * job ping tokens for the scheduler's pings.
 */
final class SyncCommand extends Command
{
    /** @var string */
    protected $signature = 'ionhour:sync {--strict : Exit with a failure code when any declaration is not provisioned}';

    /** @var string */
    protected $description = 'Upsert Ionhour declarations (scheduled jobs and configured checks) and cache job ping tokens.';

    public function handle(Schedule $schedule, DeclarationRegistry $registry, Synchronizer $synchronizer): int
    {
        // Resolving the Schedule runs the app's schedule definitions, which
        // record the declarations. Checks come from config.
        unset($schedule);
        foreach ((array) config('ionhour.checks', []) as $slug => $options) {
            $registry->declareCheck((string) $slug, is_array($options) ? $options : []);
        }

        $results = $synchronizer->run();
        if ($results === []) {
            $this->components->info('No Ionhour declarations found.');

            return self::SUCCESS;
        }

        $this->table(['Kind', 'Slug', 'Result', 'Status', 'Error'], array_map(fn ($r) => [
            $r->kind,
            $r->slug,
            $r->ok ? $r->result : 'failed',
            $r->status ?? '-',
            $r->error ?? '',
        ], $results));

        $failed = count(array_filter($results, fn ($r) => ! $r->ok));
        if ($failed > 0) {
            $this->components->warn("{$failed} declaration(s) were not provisioned; their jobs ping by slug without create=1.");
        }

        return $failed > 0 && $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }
}
