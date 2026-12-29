<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\Fragment\FragmentCache;
use WPSCache\Cache\Fragment\FragmentEndpoint;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class FragmentCacheTest extends TestCase
{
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
    }
}
