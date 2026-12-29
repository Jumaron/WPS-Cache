<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WP_REST_Response;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class RestResponseCacheTest extends TestCase
{
    public function testHitAfterPermissionsKeepsLinksPaginationAndUnfilteredBody(): void
    {
        $cache = $this->cache(['/wp/v2/posts*']);
        $cache->boot();
        $request = $this->request('/wp/v2/posts', ['slug' => ['news'], 'per_page' => 1, '_embed' => '1']);
        $response = new WP_REST_Response(['id' => 1], 200, [
            'X-WP-TotalPages' => '5', 'X-WP-Total' => 5, 'Link' => '</wp-json/wp/v2/posts?page=2>; rel="next"',
        ]);
        $response->add_link('author', 'https://example.test/wp-json/wp/v2/users/1', ['embeddable' => true]);
        $this->assertSame(null, apply_filters('rest_dispatch_request', null, $request, '/wp/v2/posts', []));
        apply_filters('rest_request_after_callbacks', $response, [], $request);
        $response->header('Allow', 'GET');
        $filtered = new WP_REST_Response(['id' => 1, 'filtered' => true]);
        apply_filters('rest_post_dispatch', $filtered, null, $request);
        $this->assertSame('MISS', $filtered->get_headers()['X-WPS-REST-Cache']);

        // Core only calls rest_dispatch_request on success. A pre-dispatch filter
        // or denied permission must never be overridden or populate the cache.
        $this->assertSame(null, apply_filters('rest_pre_dispatch', null, null, $request));
        $other = new WP_REST_Response(['other']);
        $this->assertSame($other, apply_filters('rest_dispatch_request', $other, $request));
        apply_filters('rest_post_dispatch', $other, null, $request);
        $this->assertSame([], $other->get_headers());

        $request->params = array_reverse($request->params, true);
        $hit = apply_filters('rest_dispatch_request', null, $request);
        $this->assertSame(['id' => 1], $hit->get_data());
        $this->assertSame($response->get_links(), $hit->get_links());
        $this->assertSame('5', $hit->get_headers()['X-WP-TotalPages']);
        $this->assertSame(5, $hit->get_headers()['X-WP-Total']);
        $this->assertSame($response->get_headers()['Link'], $hit->get_headers()['Link']);
        $this->assertFalse(isset($hit->get_headers()['Allow']));
        $stored = WPTestState::$transients;
        apply_filters('rest_request_after_callbacks', $hit, [], $request);
        apply_filters('rest_post_dispatch', $hit, null, $request);
        $this->assertSame('HIT', $hit->get_headers()['X-WPS-REST-Cache']);
        $this->assertSame($stored, WPTestState::$transients);
    }

    public function testOnlyPublicRoutesAndExplicitlyPublicCustomEndpointsAreCached(): void
    {
        $cache = $this->cache();
        foreach (['posts', 'pages', 'media', 'categories', 'tags'] as $type) {
            foreach (["/wp/v2/$type", "/wp/v2/$type/42"] as $route) {
                $request = $this->request($route);
                $this->fill($cache, $request, new WP_REST_Response([$route]));
                $this->assertSame([$route], $cache->read(null, $request)->get_data());
            }
        }
        $custom = $this->request('/example/v1/catalog');
        $public = new WP_REST_Response(['ok'], 200, ['Cache-Control' => 'public']);
        $this->fill($cache, $custom, $public);
        $this->assertSame(null, $cache->read(null, $custom));
        $cache = $this->cache(['/example/v1/*']);
        $this->assertSame(null, $cache->read(null, $this->request('/wp/v2/posts')));
        $this->fill($cache, $custom, new WP_REST_Response([]));
        $this->assertSame(null, $cache->read(null, $custom));
        $this->fill($cache, $custom, $public);
        $this->assertSame(['ok'], $cache->read(null, $custom)->get_data());

        $cache = $this->cache(['*']);
        foreach (['/wp/v2/users', '/wp/v2/posts/1/revisions', '/wps-cache/v1/fragment/cart', '/wc/store/v1/cart'] as $route) {
            $request = $this->request($route);
            $this->fill($cache, $request, new WP_REST_Response([], 200, ['Cache-Control' => 'public']));
            $this->assertSame(null, $cache->read(null, $request));
        }
    }

    public function testPrivateConditionalAndUnsupportedResponsesBypassPublicStorage(): void
    {
        $cache = $this->cache();
        $request = $this->request();
        foreach ([
            ['Cache-Control' => 'private, no-store'], ['Cache-Control' => 'max-age=0'], ['Vary' => 'Accept-Language'],
            ['Set-Cookie' => 'session=example'], ['WWW-Authenticate' => 'Basic'], ['ETag' => '"1"'],
        ] as $headers) {
            $this->fill($cache, $request, new WP_REST_Response([], 200, $headers));
        }
        foreach ([201, 206, 304, 403, 500] as $status) {
            $this->fill($cache, $request, new WP_REST_Response([], $status));
        }
        $this->fill($cache, $request, new WP_REST_Response([str_repeat('x', 1048576)]));
        $cache->read(null, $request);
        $cache->capture(new WP_REST_Response([]), [], $request);
        $cache->write(new WP_REST_Response([], 200, ['Vary' => '*']), null, $request);
        $this->assertSame([], WPTestState::$transients);
    }

    public function testCredentialsCookiesAndBodiesBypassReadsAndWrites(): void
    {
        $cache = $this->cache();
        $request = $this->request();
        $_SERVER['HTTP_AUTHORIZATION'] = '';
        $request->headers = ['authorization' => ''];
        $this->fill($cache, $request, new WP_REST_Response(['public']));
        $this->assertSame(['public'], $cache->read(null, $request)->get_data());
        foreach (['authorization', 'cookie', 'x-wp-nonce', 'x-api-key', 'if-none-match', 'range', 'cache-control'] as $key) {
            $request->headers = [$key => 'example'];
            $this->assertSame(null, $cache->read(null, $request));
        }
        $request->headers = [];
        foreach (['HTTP_COOKIE', 'PHP_AUTH_USER', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_WP_NONCE'] as $key) {
            $_SERVER[$key] = 'example';
            $this->assertSame(null, $cache->read(null, $request));
            unset($_SERVER[$key]);
        }
        $request->body = '{"context":"edit"}';
        $this->assertSame(null, $cache->read(null, $request));
        $request->body = '';
        $_COOKIE['session'] = 'example';
        $this->assertSame(null, $cache->read(null, $request));
        $_COOKIE = [];
        WPTestState::$loggedIn = true;
        $this->assertSame(null, $cache->read(null, $request));
        $this->fill($cache, $this->request('/wp/v2/pages'), new WP_REST_Response(['private']));
        $this->assertSame(1, count(WPTestState::$transients));
    }

    public function testOnlyBoundedPublicQueryParametersReachStorage(): void
    {
        $cache = $this->cache();
        foreach ([
            ['password' => 'example'], ['_wpnonce' => 'example'], ['consumer_secret' => 'example'],
            ['context' => 'edit'], ['status' => 'private'], ['_method' => 'GET'], ['slug' => ['token' => 1]],
            ['search' => str_repeat('a', 2050)], ['rest_route' => '/wp/v2/users'],
        ] as $params) {
            $this->fill($cache, $this->request(params: $params), new WP_REST_Response(['private']));
        }
        $this->assertSame([], WPTestState::$transients);
        $request = $this->request(params: ['slug' => ['example'], 'page' => 2, '_fields' => 'id,title']);
        $next = clone $request;
        $this->assertSame(null, $cache->read(null, $request));
        $request->params['slug'] = ['changed-by-callback'];
        $response = $cache->capture(new WP_REST_Response(['id' => 3]), [], $request);
        $cache->write($response, null, $request);
        $this->assertSame(['id' => 3], $cache->read(null, $next)->get_data());
        $this->assertSame(null, $cache->read(null, $request));
        $next->params['page'] = 1;
        $this->assertSame(null, $cache->read(null, $next));
    }

    public function testPurgeInvalidatesInFlightWritesAndUnindexedTransientValues(): void
    {
        $cache = $this->cache();
        $first = $this->request();
        $second = $this->request('/wp/v2/pages');
        $this->fill($cache, $first, new WP_REST_Response(['old']));
        $this->assertSame(null, $cache->read(null, $second));
        $response = $cache->capture(new WP_REST_Response(['in flight']), [], $second);
        $stored = WPTestState::$transients;
        $this->cache()->purge();
        $cache->write($response, null, $second);
        $this->assertSame([], $response->get_headers());
        $this->assertSame($stored, WPTestState::$transients); // External backend expires old slots naturally.
        $this->assertSame(null, $cache->read(null, $first));
        $this->assertSame(null, $cache->read(null, $second));
        $this->fill($cache, $first, new WP_REST_Response(['fresh']));
        $this->assertSame(['fresh'], $cache->read(null, $first)->get_data());
        WPTestState::$transients = $stored; // Simulate an older process finishing last.
        $this->assertSame(null, $cache->read(null, $first));
    }

    public function testCapacityBoundAndCollisionsNeverReturnAnUnrelatedPost(): void
    {
        $cache = $this->cache();
        for ($id = 1; $id <= 5001; ++$id) {
            $request = $this->request("/wp/v2/posts/$id");
            $this->assertSame(null, $cache->read(null, $request));
            $response = $cache->capture(new WP_REST_Response([$id]), [], $request);
            $cache->write($response, null, $request);
        }
        $this->assertTrue(count(WPTestState::$transients) <= 5000);
        $this->assertSame(['wpsc_rest_generation'], array_keys(WPTestState::$options));
        $hits = 0;
        for ($id = 1; $id <= 5001; ++$id) {
            $hit = $cache->read(null, $this->request("/wp/v2/posts/$id"));
            if ($hit !== null) {
                $this->assertSame([$id], $hit->get_data());
                ++$hits;
            }
        }
        $this->assertTrue($hits > 2500);
        $this->assertSame(count(WPTestState::$transients), $hits);
    }

    public function testDatabasePurgeBatchesOnlyOwnedSlotsAndOrphans(): void
    {
        $db = $GLOBALS['wpdb'] = new class {
            public string $options = 'wp_options';
            public array $names = [];
            public array $queries = [];
            public function esc_like(string $value): string { return addcslashes($value, '_%\\'); }
            public function prepare(string $sql, mixed ...$args): string {
                $this->queries[] = [$sql, $args];
                return $sql;
            }
            public function get_col(string $sql): array { return $this->names; }
            public function query(string $sql): int { return 1; }
        };
        $cache = $this->cache();
        $purge = new \ReflectionMethod($cache, 'purgeDatabaseEntries');
        for ($slot = 0; $slot < 100; ++$slot) {
            $db->names[] = "_transient_wpsc_rest_v2_$slot";
            $db->names[] = "_transient_timeout_wpsc_rest_v2_$slot";
        }
        $db->names[] = '_transient_wpsc_rest_someone_else';
        $db->names[] = '_transient_wpsc_rest_v2_5001';
        $db->names[] = 'wpsc_rest_cache_keys';
        $db->names[] = '_transient_timeout_wpsc_rest_' . str_repeat('a', 32);
        $purge->invoke($cache);
        $this->assertSame(2, count($db->queries)); // One indexed read and one batch, plus the generation update.
        $this->assertSame('\_transient\_wpsc\_rest\_%', $db->queries[0][1][0]);
        $this->assertSame(202, count(WPTestState::$evicted['options']));
        $this->assertFalse(in_array('_transient_wpsc_rest_someone_else', WPTestState::$evicted['options'], true));
        $this->assertFalse(in_array('_transient_wpsc_rest_v2_5001', WPTestState::$evicted['options'], true));
        $db->queries = [];
        $db->names = array_merge(...array_fill(0, 3, $db->names));
        $purge->invoke($cache);
        $this->assertSame(3, count($db->queries));
        $this->assertSame(500, count($db->queries[1][1][0]));
    }

    private function cache(array $routes = []): RestResponseCache
    {
        return new RestResponseCache(new Settings(['rest_cache' => true, 'rest_cache_routes' => $routes]));
    }

    private function fill(RestResponseCache $cache, object $request, WP_REST_Response $response): void
    {
        $this->assertSame(null, $cache->read(null, $request));
        $cache->capture($response, [], $request);
        $cache->write($response, null, $request);
    }

    private function request(string $route = '/wp/v2/posts', array $params = []): object
    {
        return new class($route, $params) {
            public string $body = '';
            public array $headers = [];
            public function __construct(private string $route, public array $params) {}
            public function get_method(): string { return 'GET'; }
            public function get_route(): string { return $this->route; }
            public function get_query_params(): array { return $this->params; }
            public function get_body(): string { return $this->body; }
            public function get_header(string $name): ?string { return $this->headers[$name] ?? null; }
        };
    }
}
