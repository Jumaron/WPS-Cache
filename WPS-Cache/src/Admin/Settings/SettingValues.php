<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

/** Normalizes individual fields. Dependencies between fields belong to SettingsValidator. */
final class SettingValues
{
    private const array SECRETS = [
        'redis_password' => '',
        'cf_api_token' => '',
        'pagespeed_api_key' => '',
        'uptime_heartbeat_url' => '',
        'media_offload_access_key' => '',
        'media_offload_secret_key' => '',
        'openai_api_key' => '',
    ];

    private const array RANGES = [
        'cache_lifetime' => [60, 31536000],
        'metrics_retention' => [1, 365],
        'cache_stale_ttl' => [0, 86400],
        'cache_regeneration_lock' => [1, 300],
        'rest_cache_ttl' => [10, 86400],
        'preload_concurrency' => [1, 10],
        'preload_batch_size' => [1, 500],
        'js_delay_timeout' => [0, 30000],
        'image_quality' => [1, 100],
        'image_adaptive_quality' => [1, 100],
        'image_max_width' => [0, 12000],
        'image_max_height' => [0, 12000],
        'image_adaptive_max_width' => [1, 12000],
        'image_background_batch_size' => [1, 100],
        'css_profile_retention' => [1, 365],
        'redis_port' => [1, 65535],
        'varnish_port' => [1, 65535],
        'nginx_port' => [1, 65535],
        'memcached_port' => [1, 65535],
        'redis_db' => [0, 15],
    ];

    private const array CHOICES = [
        'preload_interval' => ['hourly', 'daily', 'weekly', 'disabled'],
        'preload_source' => ['sitemap', 'wordpress', 'both'],
        'cache_query_mode' => ['ignore', 'variants', 'allowlist'],
        'cache_device_mode' => ['shared', 'mobile', 'tablet'],
        'uptime_interval' => ['hourly', 'daily'],
        'settings_preset' => ['custom', 'safe', 'balanced', 'aggressive'],
        'multisite_mode' => ['site', 'network'],
        'db_schedule' => ['disabled', 'daily', 'weekly', 'monthly'],
        'pagespeed_strategy' => ['mobile', 'desktop'],
        'js_delay_strategy' => ['interaction', 'idle', 'consent'],
    ];

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function withoutSecrets(array $settings): array
    {
        return array_replace($settings, self::SECRETS);
    }

    public static function sanitize(
        string $key,
        mixed $value,
        mixed $default,
        mixed $current,
        bool $keepBlankSecrets = true,
    ): mixed {
        if (is_array($default)) {
            return is_string($value) || is_array($value) ? self::lines($value) : $current;
        }
        if (!is_scalar($value) || ($keepBlankSecrets && isset(self::SECRETS[$key]) && trim((string) $value) === '')) {
            return $current;
        }
        if (is_bool($default)) {
            return (string) $value === '1';
        }
        if (is_int($default)) {
            [$min, $max] = self::RANGES[$key] ?? [0, PHP_INT_MAX];
            return max($min, min($max, absint($value)));
        }
        if (isset(self::CHOICES[$key])) {
            $fallback = $key === 'settings_preset' ? 'custom' : $default;
            return in_array($value, self::CHOICES[$key], true) ? $value : $fallback;
        }
        return self::text($key, (string) $value, (string) $default);
    }

    private static function text(string $key, string $value, string $default): string
    {
        // Treat passwords as opaque data. HTML sanitization corrupts credentials.
        if ($key === 'redis_password' || $key === 'media_offload_secret_key') {
            return substr(trim(str_replace("\0", '', $value)), 0, $key === 'redis_password' ? 1024 : 256);
        }
        if (in_array($key, ['cdn_url', 'cdn_css_url', 'cdn_js_url', 'cdn_media_url'], true)) {
            $url = esc_url_raw($value);
            return preg_match('~^(https?:)?//~', $url) === 1 ? $url : '';
        }
        if (in_array($key, ['uptime_heartbeat_url', 'media_offload_endpoint', 'media_offload_public_url'], true)) {
            $url = substr(esc_url_raw($value), 0, 2048);
            if (!str_starts_with($url, 'https://')) {
                return '';
            }
            return $key === 'uptime_heartbeat_url' ? $url : rtrim($url, '/');
        }

        $text = sanitize_text_field($value);
        return match ($key) {
            'redis_host', 'varnish_host', 'nginx_host', 'memcached_host' => preg_replace('/[^a-zA-Z0-9.:-]/', '', $text),
            'cf_zone_id' => preg_match('/^[a-fA-F0-9]{32}$/', $text) === 1 ? $text : '',
            'cf_api_token' => preg_replace('/[^a-zA-Z0-9_.-]/', '', substr($text, 0, 128)),
            'pagespeed_api_key', 'media_offload_access_key' => preg_replace('/[^a-zA-Z0-9_-]/', '', substr($text, 0, 128)),
            'openai_api_key' => preg_replace('/[^a-zA-Z0-9_.-]/', '', substr($text, 0, 256)),
            'openai_vision_model' => self::validated(substr($text, 0, 64), '/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/', $default),
            'redis_prefix', 'memcached_prefix' => preg_replace('/[^a-zA-Z0-9_:.-]/', '', substr($text, 0, 64)),
            'memcached_persistent_id' => preg_replace('/[^a-zA-Z0-9_.-]/', '', substr($text, 0, 64)),
            'media_offload_region' => preg_replace('/[^a-z0-9-]/', '', strtolower(substr($text, 0, 64))),
            'media_offload_bucket' => self::validated(strtolower(substr($text, 0, 63)), '/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/', ''),
            'nginx_purge_path' => self::validated('/' . ltrim($text, '/'), '~^/[a-zA-Z0-9/_-]*$~', $default),
            default => substr($text, 0, 1024),
        };
    }

    private static function validated(string $value, string $pattern, string $fallback): string
    {
        return preg_match($pattern, $value) === 1 ? $value : $fallback;
    }

    /** @return list<string> */
    private static function lines(array|string $input): array
    {
        $lines = [];
        foreach (is_array($input) ? $input : explode("\n", $input) as $line) {
            if (!is_string($line)) {
                continue;
            }
            $line = sanitize_text_field(trim($line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }
}
