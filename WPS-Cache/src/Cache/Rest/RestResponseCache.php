<?php

declare(strict_types=1);

namespace WPSCache\Cache\Rest;

use WP_REST_Response;
use WPSCache\Cache\PatternSet;
use WPSCache\Cache\ResponsePolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

/** Caches anonymous public callbacks after WordPress checks route permissions. */
final class RestResponseCache implements Module, Purgeable
{
    private const string GENERATION = 'wpsc_rest_generation';
    private const int MAX_ENTRIES = 5000;
    private const int MAX_BYTES = 1048576;
    private const string HEADER = 'X-WPS-REST-Cache';
    private const string CORE_ROUTES = '~^/wp/v2/(posts|pages|media|categories|tags)(?:/[1-9]\d*)?/?$~D';
    private const array QUERY_FIELDS = [
        '_embed', '_fields', 'page', 'per_page', 'offset', 'order', 'orderby', 'slug', 'search',
        'include', 'exclude', 'author', 'author_exclude', 'after', 'before', 'modified_after',
        'modified_before', 'parent', 'parent_exclude', 'categories', 'categories_exclude', 'tags',
        'tags_exclude', 'sticky', 'media_type', 'mime_type', 'hide_empty', 'post',
    ];
    private const array HEADERS = ['x-wp-total', 'x-wp-totalpages', 'link', 'cache-control'];

    private ?PatternSet $routes = null;

    /** @var \WeakMap<object, array{key:string, digest:string, generation:string, custom:bool, raw?:WP_REST_Response}> */
    private \WeakMap $pending;

    public function __construct(private readonly Settings $settings)
    {
        $this->pending = new \WeakMap();
    }

    public function id(): string
    {
        return 'rest';
    }

    public function boot(): void
    {
        // rest_pre_dispatch runs before validation and permission callbacks.
        add_filter('rest_dispatch_request', [$this, 'read'], PHP_INT_MAX, 2);
        add_filter('rest_request_after_callbacks', [$this, 'capture'], PHP_INT_MIN, 3);
        add_filter('rest_post_dispatch', [$this, 'write'], PHP_INT_MAX, 3);
    }

    public function read(mixed $result, object $request): mixed
    {
        unset($this->pending[$request]);
        if ($result !== null || !$this->anonymousGet($request)) {
            return $result;
        }

        $route = $request->get_route();
        $custom = !preg_match(self::CORE_ROUTES, $route);
        $patterns = $this->settings->strings('rest_cache_routes');
        if ($custom && (!$patterns || preg_match('~^/(?:wp|wps-cache|wc|wp-site-health)(?:/|$)~i', $route))) {
            return null;
        }
        if ($patterns && !($this->routes ??= new PatternSet($patterns))->matches($route)) {
            return null;
        }

        $digest = $this->digest($route, $request->get_query_params());
        if ($digest === null) {
            return null;
        }
        // Fixed slots bound both backends. A collision is a miss, never a partial match.
        $key = 'wpsc_rest_v2_' . (hexdec(substr($digest, 0, 7)) % self::MAX_ENTRIES);
        $generation = $this->generation();
        $cached = get_transient($key);
        if (!is_array($cached) || ($cached['digest'] ?? null) !== $digest ||
            ($cached['generation'] ?? null) !== $generation || !array_key_exists('data', $cached)) {
            $this->pending[$request] = compact('key', 'digest', 'generation', 'custom');
            return null;
        }

        $response = new WP_REST_Response($cached['data'], 200, $cached['headers']);
        // WordPress serializes links and embeds after rest_post_dispatch.
        foreach ($cached['links'] as $relation => $links) {
            foreach ($links as $link) {
                $response->add_link($relation, $link['href'], $link['attributes']);
            }
        }
        $response->header(self::HEADER, 'HIT');
        return $response;
    }

    public function capture(mixed $response, mixed $handler, object $request): mixed
    {
        // Save the callback result before downstream filters transform it. Those
        // filters must run once on hits too, including during nested embeds.
        if (isset($this->pending[$request]) && !is_wp_error($response)) {
            $this->pending[$request]['raw'] = clone rest_ensure_response($response);
        }
        return $response;
    }

    public function write(mixed $response, mixed $server, object $request): mixed
    {
        $pending = $this->pending[$request] ?? null;
        unset($this->pending[$request]);
        if (!isset($pending['raw']) || !$response instanceof WP_REST_Response || !$this->anonymousGet($request)) {
            return $response;
        }

        $raw = $pending['raw'];
        if (!$this->shareable($raw) || !$this->shareable($response, $pending['custom']) ||
            $pending['generation'] !== $this->generation()) {
            return $response;
        }

        $entry = [
            'digest' => $pending['digest'],
            'generation' => $pending['generation'],
            'data' => $raw->get_data(),
            'links' => $raw->get_links(),
            'headers' => $raw->get_headers(),
        ];
        $encoded = wp_json_encode($entry);
        if (is_string($encoded) && strlen($encoded) <= self::MAX_BYTES &&
            set_transient($pending['key'], $entry, max(1, $this->settings->integer('rest_cache_ttl')))) {
            $response->header(self::HEADER, 'MISS');
        }
        return $response;
    }

    private function generation(): string
    {
        $generation = get_option(self::GENERATION);
        if (!is_string($generation) || $generation === '') {
            $generation = bin2hex(random_bytes(16));
            update_option(self::GENERATION, $generation, false);
        }
        return $generation;
    }

    public function purge(): void
    {
        // An older request finishing after this point can only write its old
        // generation. No shared key list to lose updates or rewrite on every miss.
        update_option(self::GENERATION, bin2hex(random_bytes(16)), false);
        if (!wp_using_ext_object_cache()) {
            $this->purgeDatabaseEntries();
        }
    }

    private function purgeDatabaseEntries(): void
    {
        global $wpdb;

        // Anchored prefix ranges use the option_name index. Include orphaned
        // timeouts and the old hashed keys even if the legacy index lost them.
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s OR option_name = %s",
            $wpdb->esc_like('_transient_wpsc_rest_') . '%',
            $wpdb->esc_like('_transient_timeout_wpsc_rest_') . '%',
            'wpsc_rest_cache_keys',
        ));
        $names = array_filter($names, static fn(string $name): bool =>
            $name === 'wpsc_rest_cache_keys' ||
            preg_match('/^_transient_(?:timeout_)?wpsc_rest_(?:v2_(?:[0-9]{1,3}|[0-4][0-9]{3})|[a-f0-9]{32})$/D', $name) === 1
        );
        foreach (array_chunk($names, 500) as $chunk) {
            $slots = implode(',', array_fill(0, count($chunk), '%s'));
            $sql = $wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name IN ($slots)", $chunk);
            if ($wpdb->query($sql) === false) {
                // Invalidation already succeeded. Leave failed batches to expire.
                continue;
            }
            wp_cache_delete_multiple($chunk, 'options');
        }
    }

    private function anonymousGet(object $request): bool
    {
        if (!$this->settings->enabled('rest_cache') || is_user_logged_in() ||
            $request->get_method() !== 'GET' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' ||
            $_COOKIE || !empty($_SERVER['HTTP_COOKIE']) || (string) $request->get_body() !== '' ||
            ResponsePolicy::hasCredentials() || ResponsePolicy::restrictedHeaders()) {
            return false;
        }
        foreach (['authorization', 'cookie', 'x-wp-nonce', 'x-api-key', 'x-http-method-override',
            'if-modified-since', 'if-none-match', 'range', 'cache-control', 'pragma'] as $name) {
            // Apache's WordPress rewrite rules can set HTTP_AUTHORIZATION to
            // the empty string even when the visitor sent no Authorization.
            $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            if ((string) $request->get_header($name) !== '' || ($_SERVER[$serverKey] ?? '') !== '') {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $params */
    private function digest(string $route, array $params): ?string
    {
        if ($route === '' || strlen($route) > 512 || count($params) > 32 ||
            !in_array($params['context'] ?? 'view', ['view', 'embed'], true) ||
            ($params['rest_route'] ?? $route) !== $route) {
            return null;
        }
        foreach ($params as $name => $value) {
            if (!in_array($name, self::QUERY_FIELDS, true) && !in_array($name, ['context', 'rest_route'], true)) {
                return null;
            }
            $values = is_array($value) ? $value : [$value];
            if (!array_is_list($values) || count($values) > 100) {
                return null;
            }
            foreach ($values as $item) {
                if (!is_scalar($item) || (is_string($item) && strlen($item) > 2048)) {
                    return null;
                }
            }
        }
        ksort($params);
        $json = json_encode([$route, $params], JSON_UNESCAPED_SLASHES);
        return is_string($json) && strlen($json) <= 2048 ? hash('sha256', $json) : null;
    }

    private function shareable(WP_REST_Response $response, bool $requirePublic = false): bool
    {
        if ($response->get_status() !== 200) {
            return false;
        }
        $public = false;
        foreach ($response->get_headers() as $name => $value) {
            $name = strtolower($name);
            if (!is_scalar($value) || (!in_array($name, self::HEADERS, true) && $name !== 'allow')) {
                return false;
            }
            if ($name === 'cache-control') {
                if (strcasecmp(trim((string) $value), 'public') !== 0) {
                    return false;
                }
                $public = true;
            }
        }
        return !$requirePublic || $public;
    }
}
