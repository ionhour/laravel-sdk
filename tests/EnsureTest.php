<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Tests;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Ionhour\Laravel\Ensure\CronInterval;
use Ionhour\Laravel\Ensure\DeclarationRegistry;
use Ionhour\Laravel\Ensure\Duration;
use Ionhour\Laravel\Ensure\SpecBuilder;
use Ionhour\Laravel\Ensure\Upserter;
use Ionhour\Laravel\Facades\Ionhour;
use Ionhour\Laravel\IonhourManager;

final class EnsureTest extends TestCase
{
    private const KEY = 'ionh_laravel_KEYSECRETKEYSECRET';

    private const TOKEN = 'tok_LARAVELSECRETTOKEN01';

    private const API = 'https://api.ionhour.com/api';

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $logs = [];

    /** @var list<int> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = [];
        $this->sleeps = [];
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('ionhour.api_key', self::KEY);
        $this->app->forgetInstance(IonhourManager::class);
        Ionhour::clearResolvedInstances();
        $this->app->instance('ionhour.sleep', function (int $seconds): void {
            $this->sleeps[] = $seconds;
        });
        foreach (['log', 'warning', 'error', 'info'] as $method) {
            Log::shouldReceive($method)->andReturnUsing(function (...$args) use ($method): void {
                $this->logs[] = $method === 'log' ? [$args[0], $args[1], $args[2] ?? []] : [$method, $args[0], $args[1] ?? []];
            });
        }
    }

    public function test_macro_is_registered_chainable_and_records(): void
    {
        $this->assertTrue(Event::hasMacro('monitoredByIonhour'));
        $event = $this->event()->daily()->monitoredByIonhour('nightly', ['grace' => '30m']);
        $this->assertInstanceOf(Event::class, $event);
        $this->assertCount(1, app(DeclarationRegistry::class)->all());
    }

    public function test_sync_upserts_once_infers_every_and_caches_the_token(): void
    {
        $this->fakeUpsert([Http::response(['id' => 7, 'pingToken' => self::TOKEN], 201, ['Ionhour-Upsert-Result' => 'created'])]);
        $this->event()->daily()->monitoredByIonhour('nightly', ['grace' => '30m', 'severity' => 'P2']);
        $this->event()->hourly()->monitoredByIonhour('nightly', ['grace' => '30m', 'severity' => 'P2']);

        $this->artisan('ionhour:sync')->assertExitCode(0);

        $puts = $this->puts();
        $this->assertCount(1, $puts, 'one PUT per slug');
        $this->assertSame(self::API.'/v1/jobs/slug:nightly', $puts[0]->url());
        $this->assertTrue($puts[0]->hasHeader('Authorization', 'Bearer '.self::KEY));
        $this->assertEquals(
            ['intervalSeconds' => 86400, 'graceSeconds' => 1800, 'downSeverity' => 'P2', 'client' => 'laravel'],
            $puts[0]->data(),
        );

        $this->assertSame(self::TOKEN, app(\Ionhour\Laravel\Ensure\TokenCache::class)->get('nightly'));
        $this->runAfterCallbacks($this->event()->daily()->monitoredByIonhour('nightly'), 0);
        $ping = $this->lastGet();
        $this->assertSame(self::BASE.'/signals/ping/'.self::TOKEN, $ping->url());
        $this->assertFalse($ping->hasHeader('Authorization'));
        $this->assertNoSecretsLogged();
    }

    public function test_explicit_every_wins_over_inference(): void
    {
        $this->fakeUpsert([$this->okResponse()]);
        $this->event()->everyMinute()->monitoredByIonhour('fast', ['every' => '5m']);
        $this->artisan('ionhour:sync')->assertExitCode(0);
        $this->assertSame(300, $this->puts()[0]->data()['intervalSeconds']);
    }

    public function test_failures_fall_back_to_slug_without_create(): void
    {
        foreach ([[403, 'FEATURE_DISABLED'], [404, 'NOT_FOUND'], [500, null]] as $i => [$status, $code]) {
            $this->refreshApplication();
            $this->setUp();
            $slug = "daily-{$i}";
            $this->fakeUpsert(array_fill(0, 5, Http::response(['code' => $code, 'message' => self::KEY], $status)));
            $this->event()->daily()->monitoredByIonhour($slug);

            $this->artisan('ionhour:sync')->assertExitCode(0);
            $this->runAfterCallbacks($this->event()->daily()->monitoredByIonhour($slug), 0);

            $ping = $this->lastGet();
            $this->assertSame(self::API."/signals/s/{$slug}", $ping->url(), 'slug fallback without create=1');
            $this->assertTrue($ping->hasHeader('Authorization', 'Bearer '.self::KEY));
            $errors = array_filter($this->logs, fn ($l) => $l[0] === 'error');
            $this->assertCount(1, $errors, 'one error line per failed declaration');
            $error = array_values($errors)[0];
            $this->assertSame($slug, $error[2]['slug']);
            $this->assertSame($status, $error[2]['status']);
            $this->assertSame($code, $error[2]['code']);
            $this->assertNoSecretsLogged();
        }
    }

    public function test_null_ping_token_is_a_failed_upsert(): void
    {
        $this->fakeUpsert([Http::response(['id' => 1, 'pingToken' => null], 200)]);
        $this->event()->daily()->monitoredByIonhour('tokenless');
        $this->artisan('ionhour:sync --strict')->assertExitCode(1);
        $this->assertNull(app(\Ionhour\Laravel\Ensure\TokenCache::class)->get('tokenless'));
    }

    public function test_retry_after_is_honoured_and_capped(): void
    {
        $this->fakeUpsert([
            Http::response([], 429, ['Retry-After' => '30']),
            Http::response([], 503, ['Retry-After' => '3600']),
            $this->okResponse(),
        ]);
        $this->event()->daily()->monitoredByIonhour('throttled');
        $this->artisan('ionhour:sync')->assertExitCode(0);
        $this->assertSame([30, 60], $this->sleeps);
        $this->assertCount(3, $this->puts());
        $this->assertNotNull(app(\Ionhour\Laravel\Ensure\TokenCache::class)->get('throttled'));
    }

    public function test_5xx_is_retried_at_most_five_times(): void
    {
        $this->fakeUpsert(array_fill(0, 6, Http::response([], 503)));
        $this->event()->daily()->monitoredByIonhour('flaky');
        $this->artisan('ionhour:sync')->assertExitCode(0);
        $this->assertCount(5, $this->puts());
        $this->assertSame([1, 2, 2, 2], $this->sleeps);
    }

    public function test_invalid_options_and_rare_schedules_log_and_never_throw(): void
    {
        $this->fakeUpsert([$this->okResponse()]);
        $this->event()->daily()->monitoredByIonhour('bad-duration', ['grace' => '30 minutes']);
        $this->event()->monthly()->monitoredByIonhour('monthly');
        $this->event()->daily()->monitoredByIonhour('Not A Slug');

        $this->artisan('ionhour:sync')->assertExitCode(0);

        $this->assertCount(0, $this->puts());
        $this->assertCount(3, array_filter($this->logs, fn ($l) => $l[0] === 'error'));
    }

    public function test_missing_key_skips_upsert_and_pings_with_a_warning(): void
    {
        config()->set('ionhour.api_key', null);
        $this->app->forgetInstance(IonhourManager::class);
        $this->fakeUpsert([$this->okResponse()]);
        $event = $this->event()->daily()->monitoredByIonhour('keyless');

        $this->artisan('ionhour:sync')->assertExitCode(0);
        $this->runAfterCallbacks($event, 0);

        Http::assertNothingSent();
        $this->assertNotEmpty(array_filter($this->logs, fn ($l) => $l[0] === 'warning' && str_contains($l[1], 'skipped')));
    }

    public function test_configured_checks_are_upserted(): void
    {
        config()->set('ionhour.checks', ['web' => [
            'url' => 'https://app.example.com/health', 'every' => '1m', 'timeout_ms' => 5000, 'follow_redirects' => false,
        ]]);
        $this->fakeUpsert([Http::response(['id' => 9], 200, ['Ionhour-Upsert-Result' => 'updated'])]);

        $this->artisan('ionhour:sync')->assertExitCode(0);

        $put = $this->puts()[0];
        $this->assertSame(self::API.'/v1/checks/slug:web', $put->url());
        $this->assertSame([
            'intervalSeconds' => 60, 'client' => 'laravel',
            'config' => ['url' => 'https://app.example.com/health', 'timeoutMs' => 5000, 'followRedirects' => false],
        ], $put->data());
    }

    public function test_without_app_key_tokens_are_not_cached_and_pings_use_the_slug(): void
    {
        config()->set('app.key', null);
        $this->app->forgetInstance('encrypter');
        $this->fakeUpsert([$this->okResponse()]);
        $event = $this->event()->daily()->monitoredByIonhour('no-app-key');

        $this->artisan('ionhour:sync')->assertExitCode(0);
        $this->runAfterCallbacks($event, 0);

        $this->assertSame(self::API.'/signals/s/no-app-key', $this->lastGet()->url());
        $this->assertNotEmpty(array_filter($this->logs, fn ($l) => str_contains($l[1], 'could not be cached')));
    }

    public function test_duplicate_with_different_options_warns_and_first_wins(): void
    {
        $this->event()->daily()->monitoredByIonhour('dup', ['grace' => '5m']);
        $this->event()->daily()->monitoredByIonhour('dup', ['grace' => '10m']);
        $this->assertSame(['grace' => '5m'], app(DeclarationRegistry::class)->all()[0]->options);
        $this->assertNotEmpty(array_filter($this->logs, fn ($l) => str_contains($l[1], 'first declaration wins')));
    }

    public function test_cron_gap_inference(): void
    {
        $monday = 1793664000; // 2026-11-02 00:00:00 UTC, a Monday
        $this->assertSame(3600, CronInterval::maxGapSeconds('0 * * * *', 'UTC', $monday));
        $this->assertSame(86400, CronInterval::maxGapSeconds('0 3 * * *', 'UTC', $monday));
        // Every minute in business hours: the weekend gap, Fri 17:59 to Mon 09:00.
        $this->assertSame(2 * 86400 + 15 * 3600 + 60, CronInterval::maxGapSeconds('* 9-17 * * 1-5', 'UTC', $monday));
        $this->assertGreaterThan(CronInterval::MAX_SECONDS, CronInterval::maxGapSeconds('0 0 1 * *', 'UTC', $monday));
        $this->assertNull(CronInterval::maxGapSeconds('not a cron', 'UTC', $monday));
    }

    public function test_duration_spec_and_retry_after_helpers(): void
    {
        $this->assertSame(300, Duration::toSeconds('5m'));
        $this->assertNull(Duration::toSeconds('5 m'));
        $this->assertSame([null, 'every must be between 10s and 604800s'], SpecBuilder::job(['every' => '8d']));
        $this->assertSame([null, 'unknown option(s): graceSeconds'], SpecBuilder::job(['every' => '1m', 'graceSeconds' => 1]));
        $this->assertSame(10, Upserter::retryAfter('Sun, 01 Nov 2026 12:00:10 GMT', 1793534400));
        $this->assertNull(Upserter::retryAfter('soon'));
    }

    private function event(): Event
    {
        return $this->app->make(Schedule::class)->exec('true');
    }

    private function runAfterCallbacks(Event $event, int $exitCode): void
    {
        $event->exitCode = $exitCode;
        $event->callAfterCallbacks($this->app);
    }

    private function okResponse(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['id' => 1, 'pingToken' => self::TOKEN], 200, ['Ionhour-Upsert-Result' => 'unchanged']);
    }

    /** @param  list<mixed>  $responses */
    private function fakeUpsert(array $responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $response) {
            $sequence->pushResponse($response);
        }
        Http::fake([
            'api.ionhour.com/api/v1/*' => $sequence,
            '*' => Http::response(['message' => 'OK'], 200),
        ]);
    }

    /** @return list<Request> */
    private function puts(): array
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'PUT')->map(fn ($pair) => $pair[0])->values()->all();
    }

    private function lastGet(): Request
    {
        $gets = Http::recorded(fn (Request $r) => $r->method() === 'GET')->map(fn ($pair) => $pair[0])->values()->all();
        $this->assertNotEmpty($gets, 'expected a ping');

        return $gets[count($gets) - 1];
    }

    private function assertNoSecretsLogged(): void
    {
        $text = json_encode($this->logs, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::KEY, (string) $text);
        $this->assertStringNotContainsString(self::TOKEN, (string) $text);
    }
}
