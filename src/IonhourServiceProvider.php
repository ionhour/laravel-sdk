<?php

declare(strict_types=1);

namespace Ionhour\Laravel;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Encryption\Encrypter;
use Ionhour\Laravel\Console\SyncCommand;
use Ionhour\Laravel\Ensure\DeclarationRegistry;
use Ionhour\Laravel\Ensure\Redact;
use Ionhour\Laravel\Ensure\Synchronizer;
use Ionhour\Laravel\Ensure\TokenCache;
use Ionhour\Laravel\Ensure\Upserter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Throwable;

final class IonhourServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ionhour.php', 'ionhour');

        $this->app->singleton(IonhourManager::class, function ($app): IonhourManager {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('ionhour', []);

            return new IonhourManager(
                baseUrl: rtrim((string) ($config['base_url'] ?? 'https://signal.ionhour.com/api'), '/'),
                timeout: (int) ($config['timeout'] ?? 10),
                retries: (int) ($config['retries'] ?? 3),
                apiBaseUrl: rtrim((string) ($config['api_base_url'] ?? 'https://api.ionhour.com/api'), '/'),
                apiKey: self::apiKey($config),
                tokens: $app->make(TokenCache::class),
            );
        });

        $this->app->alias(IonhourManager::class, 'ionhour');
        $this->registerEnsure();
    }

    /** @param  array<string, mixed>  $config */
    private static function apiKey(array $config): ?string
    {
        $key = is_string($config['api_key'] ?? null) ? trim($config['api_key']) : '';

        return $key === '' ? null : $key;
    }

    /** @param  array<string, mixed>  $config */
    private static function apiBaseUrl(array $config): string
    {
        return rtrim((string) ($config['api_base_url'] ?? 'https://api.ionhour.com/api'), '/');
    }

    private function registerEnsure(): void
    {
        $this->app->singleton(DeclarationRegistry::class);

        $this->app->singleton(TokenCache::class, function ($app): TokenCache {
            $config = (array) $app['config']->get('ionhour', []);
            $store = $config['cache_store'] ?? null;

            return new TokenCache(
                cache: fn (): CacheFactory => $app->make(CacheFactory::class),
                encrypter: fn (): Encrypter => $app->make(Encrypter::class),
                store: is_string($store) && $store !== '' ? $store : null,
                apiBaseUrl: self::apiBaseUrl($config),
                apiKey: self::apiKey($config),
            );
        });

        $this->app->bind(Synchronizer::class, function ($app): Synchronizer {
            $config = (array) $app['config']->get('ionhour', []);
            $manager = $app->make(IonhourManager::class);
            $problem = $manager->apiKeyProblem();
            $sleep = $app->bound('ionhour.sleep') ? $app->make('ionhour.sleep') : null;

            return new Synchronizer(
                registry: $app->make(DeclarationRegistry::class),
                tokens: $app->make(TokenCache::class),
                upserter: $problem === null
                    ? new Upserter(self::apiBaseUrl($config), (string) self::apiKey($config), (int) ($config['timeout'] ?? 10), $sleep)
                    : null,
                keyProblem: $problem,
                timezone: (string) $app['config']->get('app.timezone', 'UTC'),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ionhour.php' => $this->app->configPath('ionhour.php'),
            ], 'ionhour-config');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);
        }

        $this->registerSchedulerMacro();
        $this->registerSlugSchedulerMacro();
        $this->registerMonitoredMacro();
    }

    /**
     * Add `->monitoredByIonhour($slug, $options)`: records a declaration for
     * `php artisan ionhour:sync` (with `every` inferred from the event's cron
     * expression unless given) and pings the job on success / failure through
     * its cached ping token, else the slug route without `create=1`. Never
     * throws; a skipped ping logs a warning.
     */
    private function registerMonitoredMacro(): void
    {
        if (! class_exists(Event::class) || Event::hasMacro('monitoredByIonhour')) {
            return;
        }

        $ping = static function (string $slug, string $kind): void {
            try {
                $job = app(IonhourManager::class)->declaredJob($slug);
                if ($job === null) {
                    Log::warning('Ionhour declared ping skipped: no cached ping token and slug mode is unusable.', [
                        'slug' => Redact::slug($slug),
                    ]);

                    return;
                }
                $kind === 'fail' ? $job->fail() : $job->success();
            } catch (Throwable) {
                // Monitoring must never break the scheduler.
            }
        };

        Event::macro('monitoredByIonhour', function (string $slug, array $options = []) use ($ping) {
            /** @var Event $this */
            try {
                app(DeclarationRegistry::class)->declareJob($slug, $options, $this);
            } catch (Throwable) {
                // Declarations never throw.
            }
            $this->onSuccess(fn () => $ping($slug, 'success'));
            $this->onFailure(fn () => $ping($slug, 'fail'));

            return $this;
        });
    }

    /**
     * Add `->pingIonhour($token)` to scheduled events so a scheduled
     * command pings success on exit code 0 and fail otherwise.
     */
    private function registerSchedulerMacro(): void
    {
        if (! class_exists(Event::class) || Event::hasMacro('pingIonhour')) {
            return;
        }

        Event::macro('pingIonhour', function (string $token) {
            /** @var Event $this */
            $this->onSuccess(function () use ($token): void {
                app(IonhourManager::class)->registerJob($token)->success();
            });

            $this->onFailure(function () use ($token): void {
                app(IonhourManager::class)->registerJob($token)->fail();
            });

            return $this;
        });
    }

    /**
     * Add `->pingIonhourBySlug($slug, ['create' => true])`, the slug-mode twin
     * of `pingIonhour`. The job is registered when the hook fires. If slug
     * mode is unusable then (no API key, invalid slug or options), the ping is
     * skipped with a warning so the scheduler is never interrupted. Usage-error
     * messages never contain the API key.
     */
    private function registerSlugSchedulerMacro(): void
    {
        if (! class_exists(Event::class) || Event::hasMacro('pingIonhourBySlug')) {
            return;
        }

        $ping = static function (string $slug, array $options, string $kind): void {
            try {
                $job = app(IonhourManager::class)->jobBySlug($slug, $options);
            } catch (InvalidArgumentException $e) {
                try {
                    Log::warning('Ionhour scheduler ping skipped: '.$e->getMessage(), ['slug' => $slug]);
                } catch (Throwable) {
                    // Logging must never break the scheduler.
                }

                return;
            }
            $kind === 'fail' ? $job->fail() : $job->success();
        };

        Event::macro('pingIonhourBySlug', function (string $slug, array $options = []) use ($ping) {
            /** @var Event $this */
            $this->onSuccess(fn () => $ping($slug, $options, 'success'));
            $this->onFailure(fn () => $ping($slug, $options, 'fail'));

            return $this;
        });
    }
}
