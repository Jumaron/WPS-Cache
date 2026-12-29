<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\Fragment\FragmentCache;
use WPSCache\Cache\Fragment\FragmentEndpoint;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class FragmentCacheTest extends TestCase
{
    public function testRemembersFalseAndForgetsOnlyTheRequestedGroup(): void
    {
        require_once __DIR__ . '/fragment-functions.php';
        $runs = 0;
        $producer = static function () use (&$runs): bool {
            ++$runs;
            return false;
        };
        $this->assertFalse(FragmentCache::remember('flag', $producer, 0));
        $this->assertFalse(FragmentCache::remember('flag', $producer));
        $this->assertSame(1, $runs);
        $this->assertSame(1, \WPTestState::$transients['wps-cache-fragments']['flag']['ttl']);
        FragmentCache::remember('flag', $producer, 60, 'catalog');
        $this->assertTrue(FragmentCache::forget('flag'));
        FragmentCache::remember('flag', $producer, 60, 'catalog');
        FragmentCache::remember('flag', $producer);
        $this->assertSame(3, $runs);
        FragmentCache::remember(' ', $producer);
        $this->assertFalse(FragmentCache::forget(' '));
        $this->assertSame(4, $runs);
    }

    public function testDisabledEndpointRegistersNoLoaderOrRoute(): void
    {
        (new FragmentEndpoint(new Settings()))->boot();
        $this->assertSame([], \WPTestState::$hooks);
        (new FragmentEndpoint(new Settings(['fragment_hole_punch' => true])))->boot();
        $this->assertSame(['rest_api_init', 'wp_footer'], array_keys(\WPTestState::$hooks));
    }

    public function testBuildsSignedHolePunchPlaceholder(): void
    {
        $first = FragmentCache::placeholder('cart_count', '0');
        $second = FragmentCache::placeholder('cart_count', '0');

        $this->assertSame($first, $second);
        $this->assertContains('data-wpsc-fragment=', $first);
        $this->assertContains('/wp-json/wps-cache/v1/fragment/cart_count', $first);
        $this->assertContains('token=', $first);
    }

    public function testUnroutableKeysKeepTheirFallback(): void
    {
        foreach (['', '@!', str_repeat('a', 65)] as $key) {
            $this->assertSame('loading', FragmentCache::placeholder($key, 'loading'));
        }
        $this->assertContains('data-wpsc-fragment=', FragmentCache::placeholder(str_repeat('a', 64)));
    }

    public function testSignedFragmentsRemainPrivateAndRejectInvalidTokens(): void
    {
        require_once __DIR__ . '/fragment-functions.php';
        $endpoint = new FragmentEndpoint(new Settings(['fragment_hole_punch' => true]));
        $request = new class {
            public string $token = '';

            public function get_param(string $name): string
            {
                return $name === 'key' ? 'cart' : $this->token;
            }
        };
        $this->assertTrue(is_wp_error($endpoint->render($request)));
        $request->token = FragmentCache::token('cart');
        add_filter('wpsc_render_fragment_cart', static fn(): string => '2 items');
        $response = $endpoint->render($request);
        $this->assertSame(['html' => '2 items'], $response->get_data());
        $this->assertSame('private, no-store', $response->get_headers()['Cache-Control']);
        add_filter('wpsc_render_fragment_cart', static fn(): string => str_repeat('a', 65535) . '€');
        $this->assertSame('invalid_fragment_output', $endpoint->render($request)->code);
        $this->assertSame(1, count(\WPTestState::$transients));
        $bucket = array_key_first(\WPTestState::$transients);
        \WPTestState::$transients[$bucket] = 120;
        $this->assertSame('rate_limited', $endpoint->render($request)->code);
    }
}
