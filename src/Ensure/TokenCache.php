<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Encryption\Encrypter;
use Throwable;

/**
 * Ping tokens written by `ionhour:sync` and read by scheduled pings, in the
 * Laravel cache store (`ionhour.cache_store`, default store when null). Values
 * are encrypted with the app key; the key includes a hash of the API host and
 * key, so rotating the key invalidates old entries. The cache and encrypter
 * are resolved lazily, so an app without APP_KEY still pings (by slug); a
 * token is never stored unencrypted. Never throws.
 */
final class TokenCache
{
    /**
     * @param  Closure(): CacheFactory  $cache
     * @param  Closure(): Encrypter  $encrypter
     */
    public function __construct(
        private readonly Closure $cache,
        private readonly Closure $encrypter,
        private readonly ?string $store,
        private readonly string $apiBaseUrl,
        #[\SensitiveParameter] private readonly ?string $apiKey,
    ) {
    }

    public function get(string $slug): ?string
    {
        try {
            $value = ($this->cache)()->store($this->store)->get($this->key($slug));

            return is_string($value) ? ($this->encrypter)()->decryptString($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return bool whether the token was stored */
    public function put(string $slug, #[\SensitiveParameter] string $token): bool
    {
        try {
            $encrypted = ($this->encrypter)()->encryptString($token);

            return ($this->cache)()->store($this->store)->forever($this->key($slug), $encrypted);
        } catch (Throwable) {
            return false;
        }
    }

    public function forget(string $slug): void
    {
        try {
            ($this->cache)()->store($this->store)->forget($this->key($slug));
        } catch (Throwable) {
            // A stale entry is harmless next to a failed sync; never throw.
        }
    }

    private function key(string $slug): string
    {
        $scope = substr(hash('sha256', $this->apiBaseUrl."\0".($this->apiKey ?? '')), 0, 16);

        return "ionhour:ensure:job:{$scope}:{$slug}";
    }
}
