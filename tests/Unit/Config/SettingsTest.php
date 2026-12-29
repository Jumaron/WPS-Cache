<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Config;

use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class SettingsTest extends TestCase
{
    public function testDefaultsAndOverridesAreNormalized(): void
    {
        $settings = new Settings([
            'html_cache' => false,
            'cache_lifetime' => 7200,
            'excluded_urls' => ['/cart', 42, '/account'],
            'unknown' => 'retained-for-forward-compatibility',
        ]);

        $this->assertFalse($settings->enabled('html_cache'));
        $this->assertSame(7200, $settings->integer('cache_lifetime'));
        $this->assertSame(['/cart', '/account'], $settings->strings('excluded_urls'));
        $this->assertTrue($settings->enabled('media_lazy_load'));
        $this->assertSame('retained-for-forward-compatibility', $settings->get('unknown'));
    }

    public function testDefaultsReturnAnIndependentArray(): void
    {
        $first = Settings::defaults();
        $first['cache_lifetime'] = 99;

        $this->assertSame(3600, Settings::defaults()['cache_lifetime']);
    }

    public function testRuntimePolicyHasConsistentTtlBoundsAndUniqueBypasses(): void
    {
        $settings = new Settings(['cache_lifetime' => 1, 'woo_support' => false, 'cache_bypass_cookies' => ['a', 'a', 123]]);
        $this->assertSame(60, $settings->cacheLifetime());
        $this->assertSame(['wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'a'], $settings->bypassCookies());
        $this->assertTrue(in_array('woocommerce_cart_hash', $settings->bypassCookies(true), true));
        $this->assertSame(31536000, (new Settings(['cache_lifetime' => PHP_INT_MAX]))->cacheLifetime());
        $this->assertSame('', (new Settings(['redis_host' => []]))->string('redis_host'));
    }

    public function testRepositoryOnlyNotifiesAfterAChangedSettingsArray(): void
    {
        $updates = [];
        add_action('wpscac_settings_updated', static function (array $values) use (&$updates): void {
            $updates[] = $values;
        });
        $repository = new \WPSCache\Config\SettingsRepository();
        $repository->onUpdated([], []);
        $repository->onUpdated([], false);
        $repository->onUpdated([], ['html_cache' => false]);
        $this->assertSame(1, count($updates));
        $this->assertFalse($updates[0]['html_cache']);
        $this->assertSame(3600, $updates[0]['cache_lifetime']);
    }
}
