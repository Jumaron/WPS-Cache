<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Integration;

use WPSCache\Config\Settings;
use WPSCache\Integration\WooCommerce\CacheBypass;
use WPSCache\Tests\Framework\TestCase;

final class WooCommerceCacheBypassTest extends TestCase
{
    public function testBypassesSensitivePagesAndSessionCookies(): void
    {
        $bypass = new CacheBypass(new Settings(['woo_support' => true]));
        \WPTestState::$cart = true;
        $this->assertFalse($bypass->shouldBypass());
        do_action('wp');
        $this->assertTrue($bypass->shouldBypass());

        \WPTestState::$cart = false;
        $_COOKIE['wp_woocommerce_session_abc'] = 'session';
        $this->assertTrue($bypass->shouldBypass());
    }

    public function testCanBeExplicitlyDisabled(): void
    {
        \WPTestState::$checkout = true;
        do_action('wp');
        $bypass = new CacheBypass(new Settings(['woo_support' => false]));
        $this->assertFalse($bypass->shouldBypass());
    }

    public function testCartHashAndWooCommerceApiBypassPublicPages(): void
    {
        $bypass = new CacheBypass(new Settings());
        $_COOKIE['woocommerce_cart_hash'] = 'cart';
        $this->assertTrue($bypass->shouldBypass());
        $_COOKIE = [];
        $_SERVER['REQUEST_URI'] = '/wc-api/orders';
        $this->assertTrue($bypass->shouldBypass());
    }
}
