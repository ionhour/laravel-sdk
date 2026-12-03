<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

/**
 * Outcome of one declaration upsert. Never carries the API key or the ping
 * token.
 */
final class EnsureResult
{
    /**
     * @param  'job'|'check'  $kind
     * @param  'created'|'updated'|'unchanged'|null  $result
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $kind,
        public readonly string $slug,
        public readonly ?string $result = null,
        public readonly ?int $status = null,
        public readonly ?int $id = null,
        public readonly ?string $code = null,
        public readonly ?string $error = null,
    ) {
    }
}
