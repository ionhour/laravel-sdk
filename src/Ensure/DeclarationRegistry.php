<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Process-wide declarations recorded by `->monitoredByIonhour()` and the
 * `ionhour.checks` config. A duplicate slug keeps the first declaration and
 * warns when the options differ. Never throws.
 */
final class DeclarationRegistry
{
    /** @var array<string, Declaration> keyed by "kind:slug" */
    private array $declarations = [];

    /** @param  array<string, mixed>  $options */
    public function declareJob(string $slug, array $options, ?Event $event = null): Declaration
    {
        return $this->add(new Declaration('job', $slug, $options, $event));
    }

    /** @param  array<string, mixed>  $options */
    public function declareCheck(string $slug, array $options): Declaration
    {
        return $this->add(new Declaration('check', $slug, $options));
    }

    /** @return list<Declaration> in declaration order */
    public function all(): array
    {
        return array_values($this->declarations);
    }

    private function add(Declaration $declaration): Declaration
    {
        $key = $declaration->kind.':'.$declaration->slug;
        $existing = $this->declarations[$key] ?? null;
        if ($existing === null) {
            return $this->declarations[$key] = $declaration;
        }
        if ($existing->options !== $declaration->options) {
            try {
                Log::warning('Ionhour: slug declared more than once with different options; the first declaration wins.', [
                    'kind' => $declaration->kind,
                    'slug' => Redact::slug($declaration->slug),
                ]);
            } catch (Throwable) {
                // Logging must never break the scheduler.
            }
        }

        return $existing;
    }
}
