<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Ionhour\Laravel\Job;
use Throwable;

/**
 * `PUT {api_base_url}/v1/{jobs,checks}/slug:{slug}` with the Bearer key, with
 * the family retry policy: 429, 5xx and connection errors, at most 5 attempts
 * within 2 minutes, `Retry-After` honoured up to 60 s, else 1 s then 2 s.
 * Callers run upserts one at a time. Never throws.
 */
final class Upserter
{
    public const MAX_ATTEMPTS = 5;

    public const RETRY_WINDOW_SECONDS = 120;

    public const RETRY_AFTER_CAP_SECONDS = 60;

    private const ERROR_CODE_PATTERN = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    private const TOKEN_PATTERN = '/^\S{1,512}$/D';

    /** @var Closure(int): void sleeps for whole seconds */
    private readonly Closure $sleep;

    /** @param  (Closure(int): void)|null  $sleep */
    public function __construct(
        private readonly string $apiBaseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly int $timeout,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    /**
     * @param  'job'|'check'  $kind
     * @param  array<string, mixed>  $body
     * @return array{0: EnsureResult, 1: string|null} [result, ping token]
     */
    public function upsert(string $kind, string $slug, array $body): array
    {
        $deadline = time() + self::RETRY_WINDOW_SECONDS;
        $last = ['status' => null, 'code' => null, 'error' => 'not attempted'];
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $outcome = $this->attempt($kind, $slug, $body);
            if ($outcome['kind'] === 'success') {
                return [$outcome['result'], $outcome['token']];
            }
            $last = $outcome;
            if ($outcome['kind'] === 'fatal') {
                break;
            }
            $wait = $outcome['retry_after'] !== null
                ? min($outcome['retry_after'], self::RETRY_AFTER_CAP_SECONDS)
                : ($attempt <= 1 ? 1 : 2);
            if ($attempt === self::MAX_ATTEMPTS || time() + $wait > $deadline) {
                break;
            }
            ($this->sleep)($wait);
        }

        return [new EnsureResult(
            ok: false,
            kind: $kind,
            slug: $slug,
            status: $last['status'],
            code: $last['code'],
            error: $last['error'],
        ), null];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function attempt(string $kind, string $slug, array $body): array
    {
        $url = $this->apiBaseUrl.'/v1/'.($kind === 'job' ? 'jobs' : 'checks').'/slug:'.rawurlencode($slug);
        try {
            $response = Http::withUserAgent(Job::USER_AGENT)
                ->withToken($this->apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->put($url, $body);
        } catch (Throwable $e) {
            return ['kind' => 'retry', 'status' => null, 'code' => null, 'retry_after' => null,
                'error' => Redact::scrub($e->getMessage(), $this->apiKey)];
        }

        return $response->successful()
            ? $this->success($kind, $slug, $response)
            : $this->failure($response);
    }

    /** @return array<string, mixed> */
    private function success(string $kind, string $slug, Response $response): array
    {
        $status = $response->status();
        $json = $this->decode($response);
        if ($json === null) {
            return ['kind' => 'fatal', 'status' => $status, 'code' => 'INVALID_RESPONSE', 'error' => "HTTP {$status} (INVALID_RESPONSE)"];
        }
        $token = $json['pingToken'] ?? null;
        $usable = is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1;
        if ($kind === 'job' && ! $usable) {
            // Contract: a 2xx job body without a usable token is a failed upsert.
            return ['kind' => 'fatal', 'status' => $status, 'code' => null, 'error' => "HTTP {$status} response carried no ping token"];
        }
        $header = strtolower(trim($response->header('Ionhour-Upsert-Result')));
        $result = in_array($header, ['created', 'updated', 'unchanged'], true)
            ? $header
            : ($status === 201 ? 'created' : 'updated');

        return ['kind' => 'success', 'token' => $usable ? $token : null, 'result' => new EnsureResult(
            ok: true,
            kind: $kind,
            slug: $slug,
            result: $result,
            status: $status,
            id: is_int($json['id'] ?? null) ? $json['id'] : null,
        )];
    }

    /** @return array<string, mixed> */
    private function failure(Response $response): array
    {
        $status = $response->status();
        $code = $this->decode($response)['code'] ?? null;
        $code = is_string($code) && preg_match(self::ERROR_CODE_PATTERN, $code) === 1 ? $code : null;
        $error = $code === null ? "HTTP {$status}" : "HTTP {$status} ({$code})";
        if ($status === 429 || $status >= 500) {
            return ['kind' => 'retry', 'status' => $status, 'code' => $code, 'error' => $error,
                'retry_after' => self::retryAfter($response->header('Retry-After'))];
        }

        return ['kind' => 'fatal', 'status' => $status, 'code' => $code, 'error' => $error];
    }

    /** Whole seconds from delta-seconds or an HTTP-date; null when absent. */
    public static function retryAfter(string $value, ?int $now = null): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $at = preg_match('/^[A-Za-z]{3}/', $value) === 1 ? strtotime($value) : false;

        return $at === false ? null : max(0, $at - ($now ?? time()));
    }

    /** @return array<string, mixed>|null */
    private function decode(Response $response): ?array
    {
        try {
            $decoded = json_decode(substr($response->body(), 0, 65536), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
