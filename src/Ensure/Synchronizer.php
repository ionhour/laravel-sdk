<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every recorded declaration through the upsert, one at a time, and
 * caches job ping tokens. Each failure is logged once at error level with the
 * slug, status and code, never the key or the token. Never throws.
 */
final class Synchronizer
{
    public function __construct(
        private readonly DeclarationRegistry $registry,
        private readonly TokenCache $tokens,
        private readonly ?Upserter $upserter,
        private readonly ?string $keyProblem,
        private readonly string $timezone,
    ) {
    }

    /** @return list<EnsureResult> */
    public function run(): array
    {
        $results = [];
        foreach ($this->registry->all() as $declaration) {
            $results[] = $this->sync($declaration);
        }

        return $results;
    }

    private function sync(Declaration $declaration): EnsureResult
    {
        $kind = $declaration->kind;
        $slug = $declaration->slug;
        if (preg_match(Redact::SLUG_PATTERN, $slug) !== 1) {
            return $this->failed($declaration, 'slug must match ^[a-z0-9_-]{1,64}$');
        }
        if ($this->upserter === null) {
            return $this->failed($declaration, $this->keyProblem ?? 'no API key');
        }
        [$options, $error] = $declaration->resolvedOptions($this->timezone);
        [$body, $specError] = $error === null
            ? ($kind === 'job' ? SpecBuilder::job($options) : SpecBuilder::check($options))
            : [null, $error];
        if ($body === null) {
            return $this->failed($declaration, (string) $specError);
        }

        [$result, $token] = $this->upserter->upsert($kind, $slug, $body);
        if (! $result->ok) {
            $this->report($declaration, $result);

            return $result;
        }
        if ($kind === 'job' && $token !== null && ! $this->tokens->put($slug, $token)) {
            $this->log('warning', 'Ionhour: job provisioned but its ping token could not be cached (check the cache store and APP_KEY); pings use the slug route.', $declaration, []);
        }

        return $result;
    }

    private function failed(Declaration $declaration, string $error): EnsureResult
    {
        $result = new EnsureResult(ok: false, kind: $declaration->kind, slug: Redact::slug($declaration->slug), error: $error);
        $this->report($declaration, $result);

        return $result;
    }

    private function report(Declaration $declaration, EnsureResult $result): void
    {
        if ($declaration->kind === 'job') {
            $this->tokens->forget($declaration->slug);
        }
        $this->log('error', 'Ionhour: declaration was not provisioned.', $declaration, [
            'status' => $result->status,
            'code' => $result->code,
            'error' => $result->error,
            'fallback' => $declaration->kind === 'job' ? 'pings use the slug route without create=1, or are skipped without an API key' : null,
        ]);
    }

    /** @param  array<string, mixed>  $context */
    private function log(string $level, string $message, Declaration $declaration, array $context): void
    {
        try {
            Log::log($level, $message, ['kind' => $declaration->kind, 'slug' => Redact::slug($declaration->slug)] + $context);
        } catch (Throwable) {
            // Logging must never break a deploy.
        }
    }
}
