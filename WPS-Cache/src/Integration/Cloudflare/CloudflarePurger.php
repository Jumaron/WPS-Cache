<?php

declare(strict_types=1);

namespace WPSCache\Integration\Cloudflare;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Invalidates Cloudflare's edge cache after a local cache purge. */
final class CloudflarePurger implements Module
{
    private const string API = 'https://api.cloudflare.com/client/v4/zones/';
    private const string RULE = 'wps_cache_full_page';
    private const int BATCH_SIZE = 100;

    /** @var array<string, true> */
    private array $pending = [];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function id(): string
    {
        return 'cloudflare';
    }

    public function boot(): void
    {
        add_action('wpscac_settings_updated', [$this, 'syncEdgeRule'], 20, 1);
        if ($this->configured($this->settings)) {
            add_action('wpsc_cache_cleared', [$this, 'purge'], 10, 0);
            add_action('wpsc_cache_url_cleared', [$this, 'queueUrl'], 10, 1);
            add_action('shutdown', [$this, 'flush'], PHP_INT_MAX);
        }
    }

    /** Coalesce post, home and archive invalidations from the same save. */
    public function queueUrl(string $url): void
    {
        if ((new SameOriginUrlGuard(home_url('/')))->allows($url)) {
            $this->pending[$url] = true;
            if (count($this->pending) >= self::BATCH_SIZE) {
                $this->flush();
            }
        }
    }

    public function flush(): void
    {
        if ($this->pending !== []) {
            $files = array_keys($this->pending);
            $this->pending = [];
            $this->request(['files' => $files]);
        }
    }

    public function purgeUrl(string $url): void
    {
        if ((new SameOriginUrlGuard(home_url('/')))->allows($url)) {
            $this->request(['files' => [$url]]);
        }
    }

    public function purge(): void
    {
        if ($this->request(['purge_everything' => true])) {
            $this->pending = [];
        }
    }

    /** @param array<string, mixed> $values */
    public function syncEdgeRule(array $values = []): void
    {
        $settings = $values === [] ? $this->settings : new Settings($values);
        $enabled = $this->configured($settings) && $settings->enabled('cf_edge_cache');
        if ($this->configured($this->settings) && $this->settings->enabled('cf_edge_cache') &&
            (!$enabled || $this->settings->string('cf_zone_id') !== $settings->string('cf_zone_id'))) {
            // The previous token may be the only credential for the old zone.
            $this->reconcile($this->settings, null);
        }
        if ($enabled) {
            $this->reconcile($settings, $this->edgeExpression($settings));
        }
    }

    /** A null expression may disable an existing managed rule, never create one. */
    private function reconcile(Settings $settings, ?string $expression): void
    {
        $base = self::API . rawurlencode($settings->string('cf_zone_id')) . '/rulesets';
        $lookup = $this->apiRequest($base . '/phases/http_request_cache_settings/entrypoint', 'GET', [], $settings);
        if (is_wp_error($lookup)) {
            return;
        }

        $status = wp_remote_retrieve_response_code($lookup);
        $payload = json_decode(wp_remote_retrieve_body($lookup), true);
        $ruleset = $payload['result'] ?? null;
        $missing = $status === 404 && ($payload['success'] ?? null) === false && !empty($payload['errors']);
        if (!$missing && ($status !== 200 || ($payload['success'] ?? true) !== true ||
            !is_string($ruleset['id'] ?? null) || $ruleset['id'] === '' || !is_array($ruleset['rules'] ?? null))) {
            return;
        }

        $managed = null;
        foreach ($missing ? [] : $ruleset['rules'] as $candidate) {
            if (!is_array($candidate)) {
                return;
            }
            if (($candidate['ref'] ?? '') === self::RULE) {
                if ($managed !== null || !is_string($candidate['id'] ?? null) || $candidate['id'] === '') {
                    return;
                }
                $managed = $candidate;
            }
        }
        if ($expression === null && (!$managed || ($managed['enabled'] ?? true) === false)) {
            return;
        }

        $rule = [
            'ref' => self::RULE,
            'action' => 'set_cache_settings',
            'description' => 'WPS Cache anonymous WordPress HTML',
            'expression' => $expression ?? 'false',
            'action_parameters' => [
                'cache' => true,
                'edge_ttl' => ['mode' => 'bypass_by_default'],
            ],
            'enabled' => $expression !== null,
        ];
        if ($managed && array_intersect_key($managed, $rule) == $rule) {
            return;
        }

        // A PUT to the entry point could replace someone else's concurrent changes.
        if ($missing) {
            $response = $this->apiRequest($base, 'POST', [
                'name' => 'WPS Cache full-page caching',
                'kind' => 'zone',
                'phase' => 'http_request_cache_settings',
                'rules' => [$rule],
            ], $settings);
        } else {
            $endpoint = $base . '/' . rawurlencode($ruleset['id']) . '/rules';
            if ($managed) {
                $response = $this->apiRequest($endpoint . '/' . rawurlencode($managed['id']), 'PATCH', $rule, $settings);
            } else {
                // Leave existing site-specific rules later in the evaluation order.
                $rule['position'] = ['index' => 1];
                $response = $this->apiRequest($endpoint, 'POST', $rule, $settings);
            }
        }
        $this->accepted($response);
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): bool
    {
        if (!$this->configured($this->settings)) {
            return false;
        }
        $url = self::API . rawurlencode($this->settings->string('cf_zone_id')) . '/purge_cache';
        return $this->accepted($this->apiRequest($url, 'POST', $body, $this->settings));
    }

    private function accepted(mixed $response): bool
    {
        $status = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        $payload = $status > 0 ? json_decode(wp_remote_retrieve_body($response), true) : null;
        if ($status < 200 || $status >= 300 || ($payload['success'] ?? true) !== true) {
            // Provider details and transport errors may contain credentials.
            error_log(sprintf('[WPS-Cache] Cloudflare request failed (HTTP %d).', $status));
            return false;
        }
        return true;
    }

    /** @param array<string, mixed> $body */
    private function apiRequest(string $url, string $method, array $body, Settings $settings): mixed
    {
        return wp_remote_request($url, [
            'method' => $method,
            'headers' => [
                'Authorization' => 'Bearer ' . $settings->string('cf_api_token'),
                'Content-Type' => 'application/json',
            ],
            'body' => $method === 'GET' ? null : wp_json_encode($body),
            'redirection' => 0,
            'timeout' => 5,
            'limit_response_size' => 524288,
        ]);
    }

    private function configured(Settings $settings): bool
    {
        return $settings->enabled('cf_enable')
            && $settings->string('cf_zone_id') !== ''
            && $settings->string('cf_api_token') !== '';
    }

    private function edgeExpression(Settings $settings): ?string
    {
        // Cloudflare's default cache key cannot reproduce our device classifier.
        if (!$settings->enabled('html_cache') || $settings->string('cache_device_mode') !== 'shared') {
            return null;
        }
        $site = parse_url(home_url('/'));
        if (empty($site['host'])) {
            return null;
        }
        $clauses = [
            'http.host eq "' . $this->expressionString(strtolower($site['host'])) . '"',
            'starts_with(http.request.uri.path, "' . $this->expressionString($site['path'] ?? '/') . '")',
            'http.request.method eq "GET"',
            'http.request.uri.query eq ""',
            'http.cookie eq ""',
            'not http.request.headers.truncated',
            'not http.request.uri.path contains "."',
        ];
        foreach (['authorization', 'x-wp-nonce', 'range', 'cache-control', 'pragma'] as $name) {
            $clauses[] = 'not any(http.request.headers["' . $name . '"][*] ne "")';
        }
        $paths = ['/wp-admin', '/wp-json', '/wc-api/', '/cart', '/checkout', '/my-account', '/feed'];
        foreach (array_unique([...$paths, ...$settings->strings('excluded_urls')]) as $path) {
            if ($path !== '') {
                $clauses[] = 'not lower(http.request.uri.path) contains "' . $this->expressionString(strtolower($path)) . '"';
            }
        }
        foreach ($settings->strings('cache_bypass_user_agents') as $agent) {
            if ($agent !== '') {
                $clauses[] = 'not lower(http.user_agent) contains "' . $this->expressionString(strtolower($agent)) . '"';
            }
        }
        $expression = '(' . implode(' and ', $clauses) . ')';
        return strlen($expression) <= 4096 && !preg_match('/[\x00-\x1f\x7f]/', $expression) ? $expression : null;
    }

    private function expressionString(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}
