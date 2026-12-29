<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Config\Settings;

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
        'heartbeat_frequency' => [15, 120],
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
        $safe = array_replace($settings, self::SECRETS);
        // WP-CLI option patch and older imports can store boolean flags as
        // integers or strings. Serialize the same types that the form restores.
        foreach (Settings::defaults() as $key => $default) {
            $value = $safe[$key] ?? null;
            if (is_bool($default) && in_array($value, [0, 1, '0', '1'], true)) {
                $safe[$key] = (bool) $value;
            } elseif (is_int($default) && is_string($value) && (string) (int) $value === $value) {
                $safe[$key] = (int) $value;
            }
        }
        foreach (['cdn_url', 'cdn_css_url', 'cdn_js_url', 'cdn_media_url', 'media_offload_endpoint', 'media_offload_public_url'] as $key) {
            if (isset($safe[$key]) && (!is_string($safe[$key]) || parse_url($safe[$key], PHP_URL_USER) !== null || str_contains($safe[$key], '?'))) {
                $safe[$key] = '';
            }
        }
        foreach (['resource_preload_urls', 'self_host_asset_urls', 'font_preload_urls', 'dns_prefetch_urls', 'preconnect_urls'] as $key) {
            if (is_array($safe[$key] ?? null)) {
                $safe[$key] = array_values(array_filter($safe[$key], static fn(mixed $url): bool =>
                    is_string($url) && parse_url($url, PHP_URL_USER) === null));
            }
        }
        return $safe;
    }

    /** Only field names are recorded in history. Credentials stay in the current option. */
    public static function populatedSecrets(array $settings): array
    {
        return array_keys(array_filter(array_intersect_key($settings, self::SECRETS),
            static fn(mixed $value): bool => is_string($value) && $value !== ''));
    }

    /** Imports and rollbacks must not silently forward saved credentials to a different server. */
    public static function canReuseCredentials(array $changes, array $current, bool $keepBlankSecrets = true): bool
    {
        $redis = defined('WP_REDIS_PASSWORD') ? WP_REDIS_PASSWORD !== ''
            : $current['redis_password'] !== '' && ($keepBlankSecrets || $changes['redis_password'] !== '');
        $s3 = defined('WPSC_S3_SECRET_KEY') ? WPSC_S3_SECRET_KEY !== ''
            : $current['media_offload_secret_key'] !== '' && ($keepBlankSecrets || $changes['media_offload_secret_key'] !== '');
        foreach (['redis_host' => $redis, 'redis_port' => $redis, 'redis_tls' => $redis, 'media_offload_endpoint' => $s3] as $key => $protected) {
            if ($protected && array_key_exists($key, $changes) && $changes[$key] !== $current[$key]) {
                return false;
            }
        }
        return true;
    }

    public static function sanitize(
        string $key,
        mixed $value,
        mixed $default,
        mixed $current,
        bool $keepBlankSecrets = true,
    ): mixed {
        if (is_array($default)) {
            return is_string($value) || is_array($value) ? self::lines($key, $value) : $current;
        }
        if (!is_scalar($value) || ($keepBlankSecrets && isset(self::SECRETS[$key]) && trim((string) $value) === '')) {
            return $current;
        }
        if (is_bool($default)) {
            return match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => $current,
            };
        }
        if (is_int($default)) {
            if (!is_int($value) && (!is_string($value) || !preg_match('/^-?[0-9]+$/D', $value))) {
                return $current;
            }
            [$min, $max] = self::RANGES[$key] ?? [0, PHP_INT_MAX];
            return max($min, min($max, (int) $value));
        }
        if (isset(self::CHOICES[$key])) {
            $fallback = $key === 'settings_preset' ? 'custom' : $default;
            return in_array($value, self::CHOICES[$key], true) ? $value : $fallback;
        }
        if (!is_string($value)) {
            return $current;
        }
        $text = self::text($key, $value, (string) $default);
        return $keepBlankSecrets && isset(self::SECRETS[$key]) && $text === '' ? $current : $text;
    }

    private static function text(string $key, string $value, string $default): string
    {
        // Treat passwords as opaque data. HTML sanitization corrupts credentials.
        if ($key === 'redis_password' || $key === 'media_offload_secret_key') {
            return !str_contains($value, "\0") && strlen($value) <= ($key === 'redis_password' ? 1024 : 256) ? $value : '';
        }
        if (in_array($key, ['cdn_url', 'cdn_css_url', 'cdn_js_url', 'cdn_media_url'], true)) {
            return self::origin($value, false);
        }
        if (in_array($key, ['uptime_heartbeat_url', 'media_offload_endpoint', 'media_offload_public_url'], true)) {
            return self::origin($value, true, $key === 'uptime_heartbeat_url');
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

    private static function origin(string $value, bool $https, bool $heartbeat = false): string
    {
        $value = trim($value);
        $relative = !$https && str_starts_with($value, '//');
        $url = esc_url_raw($relative ? 'https:' . $value : $value);
        $parts = parse_url($url);
        if (strlen($url) > 2048 || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])
            || (!$heartbeat && isset($parts['query'])) || !in_array($parts['scheme'] ?? '', $https ? ['https'] : ['https', 'http'], true)) {
            return '';
        }
        return $heartbeat ? $url : rtrim($relative ? substr($url, 6) : $url, '/');
    }

    private static function validated(string $value, string $pattern, string $fallback): string
    {
        return preg_match($pattern, $value) === 1 ? $value : $fallback;
    }

    /** @return list<string> */
    private static function lines(string $key, array|string $input): array
    {
        $lines = [];
        $root = $key === 'image_custom_folders' ? realpath(WP_CONTENT_DIR) : null;
        foreach (is_array($input) ? $input : explode("\n", $input) as $line) {
            if (!is_string($line)) {
                continue;
            }
            $line = sanitize_text_field(trim($line));
            if ($key === 'image_custom_folders') {
                if (!$root || !str_starts_with(str_replace('\\', '/', $line), str_replace('\\', '/', $root) . '/')) {
                    continue;
                }
                $resolved = !str_contains($line, "\0") ? realpath($line) : false;
                if (!$resolved || !is_dir($resolved) || !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                $line = $resolved;
            }
            if ($line !== '') {
                $lines[$line] = $line;
            }
        }
        return array_values($lines);
    }
}
