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
    public function testPostDispatchPreservesHitAndPaginationAndPurgeClearsIndex(): void
    {
        $cache = new RestResponseCache(new Settings([
            'rest_cache' => true,
            'rest_cache_routes' => ['/wp/v2/posts*'],
        ]));
        $cache->boot();
        $request = $this->request('/wp/v2/posts');
        $response = new WP_REST_Response(['id' => 1], 200, ['X-WP-TotalPages' => '5']);
        $response->add_link('author', 'https://example.test/wp-json/wp/v2/users/1', ['embeddable' => true]);
        $this->assertSame(null, apply_filters('rest_pre_dispatch', null, null, $request));
        apply_filters('rest_post_dispatch', $response, null, $request);
        $this->assertSame('MISS', $response->get_headers()['X-WPS-REST-Cache']);

        $hit = apply_filters('rest_pre_dispatch', null, null, $request);
        $this->assertSame(['id' => 1], $hit->get_data());
        $this->assertSame($response->get_links(), $hit->get_links());
        $this->assertSame('5', array_change_key_case($hit->get_headers())['x-wp-totalpages']);
        apply_filters('rest_post_dispatch', $hit, null, $request);
        $this->assertSame('HIT', $hit->get_headers()['X-WPS-REST-Cache']);
        $this->assertSame(1, count(WPTestState::$transients));

        $cache->purge();
        $this->assertSame([], WPTestState::$transients);
        $this->assertFalse(isset(WPTestState::$options['wpsc_rest_cache_keys']));
    }

    public function testPrivateAndDynamicResponsesBypassPublicStorage(): void
    {
        $cache = new RestResponseCache(new Settings(['rest_cache' => true]));
        foreach (['/wp/v2/users', '/wps-cache/v1/fragment/cart', '/wc/store/v1/cart'] as $route) {
            $cache->write(new WP_REST_Response(['data']), null, $this->request($route));
        }

        $request = $this->request('/wp/v2/posts');
        foreach ([
            new WP_REST_Response([], 200, ['Cache-Control' => 'private, no-store']),
            new WP_REST_Response([], 200, ['Set-Cookie' => 'session=example']),
            new WP_REST_Response([], 500),
        ] as $response) {
            $cache->write($response, null, $request);
        }
        WPTestState::$loggedIn = true;
        $cache->write(new WP_REST_Response([]), null, $request);
        $this->assertSame([], WPTestState::$transients);
    }

    public function testOriginalQueryKeysSurviveWordPressParameterSanitization(): void
    {
        $cache = new RestResponseCache(new Settings(['rest_cache' => true]));
        $request = new class {
            public array $params = ['slug' => 'example'];
            public function get_query_params(): array { return $this->params; }
            public function get_method(): string { return 'GET'; }
            public function get_route(): string { return '/wp/v2/posts'; }
        };
        $next = clone $request;
        $this->assertSame(null, $cache->read(null, null, $request));
        $request->params = ['slug' => ['example']];
        $cache->write(new WP_REST_Response(['id' => 3]), null, $request);
        $this->assertSame(['id' => 3], $cache->read(null, null, $next)->get_data());
        $_SERVER['HTTP_COOKIE'] = 'wp-postpass_example=private';
        $this->assertSame(null, $cache->read(null, null, $next));
        unset($_SERVER['HTTP_COOKIE']);
        $next->params = ['password' => 'private'];
        $cache->write(new WP_REST_Response(['id' => 4]), null, $next);
        $this->assertSame(1, count(WPTestState::$transients));
    }

    private function request(string $route): object
    {
        return new class($route) {
            public function __construct(private string $route) {}
            public function get_method(): string { return 'GET'; }
            public function get_route(): string { return $this->route; }
            public function get_query_params(): array { return ['page' => 1]; }
        };
    }
}
