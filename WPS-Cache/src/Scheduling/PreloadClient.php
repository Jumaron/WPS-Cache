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

    public function __construct(private Settings $settings, private SameOriginUrlGuard $guard)
    {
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
            'timeout' => max(1, $timeout),
            'redirection' => 0,
            'cookies' => [],
            // A real GET must reach the renderer, but we need only the status.
            'limit_response_size' => 1,
            'decompress' => false,
            'sslverify' => apply_filters('https_local_ssl_verify', true),
        ];
        $codes = [];
        foreach ($this->agents as $variant => $agent) {
            $response = wp_safe_remote_get($url, $options + ['headers' => ['User-Agent' => $agent]]);
            $codes[$variant] = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        }
        return $codes;
    }
}
