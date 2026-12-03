<?php

declare(strict_types=1);

namespace Ionhour\Laravel\Ensure;

/**
 * Validates declaration options and builds the PUT body. Never throws: an
 * invalid spec yields an error string naming the field and range, never the
 * rejected value. Options are snake_case and map to the v1 wire names.
 */
final class SpecBuilder
{
    public const CLIENT = 'laravel';

    private const SEVERITIES = ['P1', 'P2', 'P3', 'P4'];

    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH'];

    private const JOB_LIMITS = ['every' => [10, 604800], 'grace' => [5, 86400]];

    private const CHECK_LIMITS = ['every' => [10, 3600], 'grace' => [5, 60]];

    /** snake_case option => [wire key, kind]. */
    private const CHECK_CONFIG = [
        'timeout_ms' => ['timeoutMs', 'int'],
        'expected_status_min' => ['expectedStatusMin', 'int'],
        'expected_status_max' => ['expectedStatusMax', 'int'],
        'follow_redirects' => ['followRedirects', 'bool'],
        'max_redirects' => ['maxRedirects', 'int'],
        'block_http_downgrade' => ['blockHttpDowngrade', 'bool'],
        'fail_after_consecutive' => ['failAfterConsecutive', 'int'],
        'resolve_after_consecutive_success' => ['resolveAfterConsecutiveSuccess', 'int'],
        'latency_warn_ms' => ['latencyWarnMs', 'int'],
        'ssl_expiry_warn_days' => ['sslExpiryWarnDays', 'int'],
        'body_contains' => ['bodyContains', 'string'],
        'body_not_contains' => ['bodyNotContains', 'string'],
    ];

    private const COMMON_KEYS = ['every', 'grace', 'severity', 'late_severity', 'name', 'project_id', 'mute_notifications'];

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: array<string, mixed>|null, 1: string|null} [body, error]
     */
    public static function job(array $options): array
    {
        if (! array_key_exists('every', $options)) {
            return [null, 'every is required (for example "5m"), or schedule the event with a cron expression'];
        }
        $unknown = array_diff(array_keys($options), self::COMMON_KEYS);
        if ($unknown !== []) {
            return [null, 'unknown option(s): '.implode(', ', $unknown)];
        }

        return self::common($options, self::JOB_LIMITS);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public static function check(array $options): array
    {
        $allowed = [...self::COMMON_KEYS, 'url', 'method', 'custom_headers', 'regions', ...array_keys(self::CHECK_CONFIG)];
        $unknown = array_diff(array_keys($options), $allowed);
        if ($unknown !== []) {
            return [null, 'unknown option(s): '.implode(', ', $unknown)];
        }
        [$body, $error] = self::common($options, self::CHECK_LIMITS);
        if ($error !== null) {
            return [null, $error];
        }
        [$config, $error] = self::checkConfig($options);
        if ($error !== null) {
            return [null, $error];
        }

        return [[...$body, 'config' => $config], null];
    }

    /**
     * @param  array<string, mixed>  $o
     * @param  array{every: array{int, int}, grace: array{int, int}}  $limits
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private static function common(array $o, array $limits): array
    {
        $body = [];
        foreach (['every' => 'intervalSeconds', 'grace' => 'graceSeconds'] as $field => $wire) {
            if (! array_key_exists($field, $o)) {
                continue;
            }
            [$min, $max] = $limits[$field];
            $seconds = Duration::toSeconds($o[$field]);
            if ($seconds === null) {
                return [null, "{$field} must be a duration like \"30s\", \"5m\", \"2h\" or \"1d\""];
            }
            if ($seconds < $min || $seconds > $max) {
                return [null, "{$field} must be between {$min}s and {$max}s"];
            }
            $body[$wire] = $seconds;
        }
        foreach (['severity' => 'downSeverity', 'late_severity' => 'lateSeverity'] as $field => $wire) {
            if (! array_key_exists($field, $o)) {
                continue;
            }
            if (! in_array($o[$field], self::SEVERITIES, true)) {
                return [null, "{$field} must be one of P1, P2, P3, P4"];
            }
            $body[$wire] = $o[$field];
        }
        if (array_key_exists('name', $o)) {
            if (! is_string($o['name']) || $o['name'] === '' || mb_strlen($o['name']) > 255) {
                return [null, 'name must be a string of 1-255 characters'];
            }
            $body['name'] = $o['name'];
        }
        if (array_key_exists('project_id', $o)) {
            if (! is_int($o['project_id']) || $o['project_id'] < 1) {
                return [null, 'project_id must be a positive integer'];
            }
            $body['projectId'] = $o['project_id'];
        }
        if (array_key_exists('mute_notifications', $o)) {
            if (! is_bool($o['mute_notifications'])) {
                return [null, 'mute_notifications must be a bool'];
            }
            $body['muteNotifications'] = $o['mute_notifications'];
        }
        $body['client'] = self::CLIENT;

        return [$body, null];
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private static function checkConfig(array $o): array
    {
        $url = $o['url'] ?? null;
        $scheme = is_string($url) ? parse_url($url, PHP_URL_SCHEME) : null;
        if (! is_string($url) || ! in_array($scheme, ['http', 'https'], true) || parse_url($url, PHP_URL_HOST) === null) {
            return [null, 'url must be an absolute http(s) URL'];
        }
        $config = ['url' => $url];
        if (array_key_exists('method', $o)) {
            if (! is_string($o['method']) || ! in_array(strtoupper($o['method']), self::METHODS, true)) {
                return [null, 'method must be one of GET, HEAD, POST, PUT, PATCH'];
            }
            $config['method'] = strtoupper($o['method']);
        }
        if (array_key_exists('custom_headers', $o)) {
            $headers = $o['custom_headers'];
            if (! is_array($headers) || array_filter($headers, fn ($v, $k) => ! is_string($k) || ! is_string($v), ARRAY_FILTER_USE_BOTH) !== []) {
                return [null, 'custom_headers must be an array of string values keyed by header name'];
            }
            if ($headers !== []) {
                $config['customHeaders'] = $headers;
            }
        }
        if (array_key_exists('regions', $o)) {
            if (! is_array($o['regions']) || ! array_is_list($o['regions']) || array_filter($o['regions'], fn ($v) => ! is_string($v)) !== []) {
                return [null, 'regions must be a list of region ids'];
            }
            $config['regions'] = $o['regions'];
        }
        foreach (self::CHECK_CONFIG as $field => [$wire, $kind]) {
            if (! array_key_exists($field, $o)) {
                continue;
            }
            $value = $o[$field];
            $ok = match ($kind) {
                'int' => is_int($value),
                'bool' => is_bool($value),
                default => is_string($value),
            };
            if (! $ok) {
                return [null, "{$field} must be ".($kind === 'int' ? 'an int' : "a {$kind}")];
            }
            $config[$wire] = $value;
        }

        return [$config, null];
    }
}
