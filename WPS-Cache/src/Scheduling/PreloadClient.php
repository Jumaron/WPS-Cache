<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Cache\Page\QueryPolicy;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Keep cron, AJAX and CLI cache variants in sync with DeviceClassifier. */
final readonly class PreloadClient
{
    /** @var array<string, string> */
    private array $agents;
    /** @var list<string> */
    private array $excluded;
    private QueryPolicy $queries;
    private ?\CurlShareHandle $connections;

    public function __construct(private Settings $settings, private SameOriginUrlGuard $guard)
    {
        $pool = defined('CURL_LOCK_DATA_CONNECT') && function_exists('curl_share_init')
            && function_exists('curl_share_setopt') && function_exists('curl_setopt') && function_exists('curl_exec')
            ? curl_share_init() : null;
        $this->connections = $pool && curl_share_setopt($pool, CURLSHOPT_SHARE, CURL_LOCK_DATA_CONNECT) ? $pool : null;
        $this->queries = new QueryPolicy($settings->all());
        $this->excluded = array_merge(['/wp-admin', '/wp-login.php', '/xmlrpc.php', '/wp-cron.php'], $settings->strings('excluded_urls'));
        $mode = $settings->string('cache_device_mode');
        $name = 'WPS-Cache-Preloader/' . WPSC_VERSION;
        $agents = ['desktop' => $name];
        if ($mode !== 'shared') {
            $agents['mobile'] = 'Mozilla/5.0 (iPhone) Mobile ' . $name;
        }
        if ($mode === 'tablet') {
            $agents['tablet'] = 'Mozilla/5.0 (iPad) ' . $name;
        }
        $this->agents = $agents;
    }

    public static function isLiteSpeed(): bool
    {
        return PHP_SAPI === 'litespeed' || stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'litespeed') !== false;
    }

    public function sitemap(string $url, int $timeout): string
    {
        if (!$this->settings->enabled('html_cache') || !$this->guard->allows($url)) {
            return '';
        }
        $response = $this->get($url, max(1, $timeout), ['limit_response_size' => 5 * 1024 * 1024]);
        return !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
            ? wp_remote_retrieve_body($response) : '';
    }

    /**
     * Reuse the same HTTP connection within a batch. Opening a new loopback
     * for each variant can strand PHP children on different LSAPI workers.
     * @param array<string, mixed> $options
     * @return array<string, mixed>|\WP_Error
     */
    private function get(string $url, int $timeout, array $options): array|\WP_Error
    {
        $options['redirection'] = 0;
        $options['cookies'] = [];
        $pool = $this->connections;
        $attach = static function (\CurlHandle $handle, array $args, string $target) use ($pool, $url): void {
            if ($target === $url && $pool !== null) {
                curl_setopt($handle, CURLOPT_SHARE, $pool);
            }
        };
        if ($pool !== null) {
            $options['httpversion'] = '1.1';
            $options['headers']['Connection'] = 'keep-alive';
            add_action('http_api_curl', $attach, 10, 3);
        }
        try {
            // A loopback can land on the worker waiting for this very request.
            // Give a fresh connection the remaining budget only on timeouts.
            $first = $timeout >= 5 && $pool !== null && self::isLiteSpeed() ? 2 : $timeout;
            $result = wp_safe_remote_get($url, ['timeout' => $first] + $options);
            if ($first < $timeout && is_wp_error($result) && str_contains($result->get_error_message(), 'cURL error 28:')) {
                return wp_safe_remote_get($url, ['timeout' => $timeout - $first] + $options);
            }
            return $result;
        } finally {
            if ($pool !== null) {
                remove_action('http_api_curl', $attach);
            }
        }
    }

    /** Recheck queued pages against the current site's policy before any HTTP request. */
    public function canWarm(string $url): bool
    {
        if (!$this->settings->enabled('html_cache') || !$this->guard->allows($url)) {
            return false;
        }
        $parts = parse_url($url);
        $query = $parts['query'] ?? '';
        $uri = ($parts['path'] ?? '/') . ($query === '' ? '' : '?' . $query);
        foreach ($this->excluded as $fragment) {
            if ($fragment !== '' && str_contains($uri, $fragment)) {
                return false;
            }
        }
        if ($query === '') {
            return true;
        }
        if (strlen($query) > QueryPolicy::MAX_LENGTH) {
            return false;
        }
        parse_str($query, $parameters);
        return (!isset($parameters['s']) || $this->settings->enabled('cache_search'))
            && (!isset($parameters['feed']) || $this->settings->enabled('cache_feeds'))
            && !$this->queries->shouldBypass($parameters, $query);
    }

    /** @return array<string, int> HTTP status per attempted variant. Zero indicates a transport failure. */
    public function warm(string $url, int $timeout = 5): array
    {
        if (!$this->canWarm($url)) {
            return [];
        }

        $options = [
            // A real GET must reach the renderer, but we need only the status.
            'limit_response_size' => 1,
            'decompress' => false,
            'sslverify' => apply_filters('https_local_ssl_verify', true),
        ];
        $codes = [];
        foreach ($this->agents as $variant => $agent) {
            $response = $this->get($url, max(1, $timeout), $options + ['headers' => ['User-Agent' => $agent]]);
            $codes[$variant] = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        }
        return $codes;
    }
}
