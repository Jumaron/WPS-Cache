<?php

declare(strict_types=1);

namespace WPSCache\Cache\Rest;

use WPSCache\Cache\PatternSet;
use WPSCache\Cache\ResponsePolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

/** Caches successful anonymous REST responses with their pagination metadata. */
final class RestResponseCache implements Module, Purgeable
{
    private const string INDEX_OPTION = 'wpsc_rest_cache_keys';
    private const int MAX_ENTRIES = 5000;
    private const int MAX_BYTES = 1048576;
    private const string HEADER = 'X-WPS-REST-Cache';

    private ?PatternSet $routes = null;

    /** @var \WeakMap<object, string> */
    private \WeakMap $requestKeys;

    public function __construct(private readonly Settings $settings)
    {
        $this->requestKeys = new \WeakMap();
    }

    public function id(): string
    {
        return 'rest';
    }

    public function boot(): void
    {
        add_filter('rest_pre_dispatch', [$this, 'read'], 10, 3);
        add_filter('rest_post_dispatch', [$this, 'write'], 10, 3);
    }

    public function read(mixed $result, mixed $server, mixed $request): mixed
    {
        if ($result !== null || !$this->cacheableRequest($request)) {
            return $result;
        }

        // Core can turn slug=foo into slug[0]=foo during dispatch. Both phases
        // must use the original query, including during nested embed requests.
        $key = $this->requestKeys[$request] = $this->key($request);
        $cached = get_transient($key);
        if (!is_array($cached) || !array_key_exists('data', $cached)) {
            return null;
        }

        $response = rest_ensure_response($cached['data']);
        $response->set_status((int) ($cached['status'] ?? 200));
        foreach ((array) ($cached['headers'] ?? []) as $name => $value) {
            if (is_scalar($value)) {
                $response->header($name, (string) $value);
            }
        }
        // WordPress serializes links and embeds after rest_post_dispatch. get_data()
        // alone omits them on single-resource responses.
        foreach ($cached['links'] ?? [] as $relation => $links) {
            foreach ($links as $link) {
                $response->add_link($relation, $link['href'], $link['attributes']);
            }
        }
        $response->header(self::HEADER, 'HIT');
        return $response;
    }

    public function write(mixed $response, mixed $server, mixed $request): mixed
    {
        if (!is_object($response) || !method_exists($response, 'get_data')) {
            return $response;
        }

        $headers = method_exists($response, 'get_headers') ? (array) $response->get_headers() : [];
        $headers = array_change_key_case($headers);
        // WordPress calls post_dispatch for hits too. Never renew a hit's TTL or rewrite its marker.
        if (
            ($headers['x-wps-rest-cache'] ?? '') === 'HIT' || isset($headers['set-cookie']) ||
            preg_match('/\b(?:private|no-store|no-cache)\b/i', (string) ($headers['cache-control'] ?? '')) ||
            !$this->cacheableRequest($request)
        ) {
            return $response;
        }

        $status = method_exists($response, 'get_status') ? (int) $response->get_status() : 200;
        if ($status < 200 || $status >= 300) {
            return $response;
        }

        $data = $response->get_data();
        $links = method_exists($response, 'get_links') ? $response->get_links() : [];
        $encoded = wp_json_encode([$data, $links]);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) {
            return $response;
        }

        $key = $this->requestKeys[$request] ?? $this->key($request);
        $entry = [
            'status' => $status,
            'data' => $data,
            'links' => $links,
            'headers' => array_intersect_key($headers, ['x-wp-total' => true, 'x-wp-totalpages' => true, 'link' => true]),
        ];
        if (set_transient($key, $entry, $this->settings->integer('rest_cache_ttl'))) {
            $this->index($key);
        }
        if (method_exists($response, 'header')) {
            $response->header(self::HEADER, 'MISS');
        }
        return $response;
    }

    private function index(string $key): void
    {
        $keys = get_option(self::INDEX_OPTION, []);
        $keys = is_array($keys) ? $keys : [];
        if (in_array($key, $keys, true)) {
            return;
        }

        if (count($keys) >= self::MAX_ENTRIES) {
            $oldest = array_shift($keys);
            if (is_string($oldest) && str_starts_with($oldest, 'wpsc_rest_')) {
                delete_transient($oldest);
            }
        }
        $keys[] = $key;
        update_option(self::INDEX_OPTION, $keys, false);
    }

    public function purge(): void
    {
        $keys = get_option(self::INDEX_OPTION, []);
        if (!is_array($keys) || $keys === []) {
            return;
        }

        $keys = array_filter($keys, static fn(mixed $key): bool =>
            is_string($key) && preg_match('/^wpsc_rest_[a-f0-9]{32}$/D', $key)
        );
        if (!wp_using_ext_object_cache()) {
            $this->purgeDatabaseEntries($keys);
        } else {
            foreach ($keys as $key) {
                delete_transient($key);
            }
        }
        delete_option(self::INDEX_OPTION);
    }

    /** @param array<int, string> $keys */
    private function purgeDatabaseEntries(array $keys): void
    {
        global $wpdb;

        // delete_transient() can do four queries per entry. Bound each statement
        // and evict both option keys from WordPress's in-request cache too.
        foreach (array_chunk($keys, 250) as $chunk) {
            $names = [];
            foreach ($chunk as $key) {
                $names[] = '_transient_' . $key;
                $names[] = '_transient_timeout_' . $key;
            }
            $slots = implode(',', array_fill(0, count($names), '%s'));
            $sql = $wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name IN ($slots)", $names);
            if ($wpdb->query($sql) === false) {
                // Keep a failed batch from interrupting a WordPress post update.
                foreach ($chunk as $key) {
                    delete_transient($key);
                }
                continue;
            }
            wp_cache_delete_multiple($names, 'options');
        }
    }

    private function cacheableRequest(mixed $request): bool
    {
        if (
            !$this->settings->enabled('rest_cache') || is_user_logged_in() || !is_object($request) ||
            !method_exists($request, 'get_method') || strtoupper((string) $request->get_method()) !== 'GET' ||
            !method_exists($request, 'get_route') || ResponsePolicy::hasCredentials() || ResponsePolicy::restrictedHeaders()
        ) {
            return false;
        }

        $cookies = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
        if ($cookies !== '') {
            foreach ($this->settings->bypassCookies() as $cookie) {
                if (str_contains($cookies, $cookie)) {
                    return false;
                }
            }
        }
        $params = method_exists($request, 'get_query_params') ? (array) $request->get_query_params() : [];
        if (isset($params['password']) || isset($params['_wpnonce']) || !empty($_SERVER['HTTP_X_WP_NONCE'])) {
            return false;
        }

        $route = (string) $request->get_route();
        if ($route === '' || preg_match('~^/(?:wps-cache/v1/fragment|wc/store(?:/v\d+)?/(?:cart|checkout))(?:/|$)~i', $route)) {
            return false;
        }

        $patterns = $this->settings->strings('rest_cache_routes');
        if ($patterns === []) {
            return !str_starts_with(strtolower($route), '/wp/v2/users');
        }

        $this->routes ??= new PatternSet($patterns);
        return $this->routes->matches($route);
    }

    private function key(object $request): string
    {
        $params = method_exists($request, 'get_query_params') ? (array) $request->get_query_params() : [];
        ksort($params);
        return 'wpsc_rest_' . md5($request->get_route() . '?' . http_build_query($params));
    }
}
