<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Server\ServerConfigGenerator;
use WPSCache\Tests\Framework\TestCase;

final class ServerConfigGeneratorTest extends TestCase
{
    public function testUsesTtlAndCustomCookiesInNginxRecipe(): void
    {
        $recipe = (new ServerConfigGenerator())->nginx(new Settings([
            'cache_lifetime' => 7200,
            'cache_bypass_cookies' => ['membership_session'],
        ]));

        $this->assertContains('inactive=7200s', $recipe);
        $this->assertContains('membership_session', $recipe);
        $this->assertContains('expires 1d;', $recipe);
    }

    public function testUsesCommonCookiePolicyAndBoundsTheGeneratedTtl(): void
    {
        $recipe = (new ServerConfigGenerator())->nginx(new Settings(['cache_lifetime' => 0]));
        $this->assertContains('wp\\-postpass', $recipe);
        $this->assertContains('comment_author_', $recipe);
        $this->assertContains('inactive=60s', $recipe);
    }

    public function testOnlyPublicPageHitsOrMissesCanPopulateFastCgi(): void
    {
        $recipe = (new ServerConfigGenerator())->nginx(new Settings([
            'cache_bypass_user_agents' => ['Membership Bot'],
            'excluded_urls' => ['/members', '"; bad $value'],
        ]));
        foreach ([
            '$http_authorization', '$http_x_wp_nonce', '$http_range', '$request_uri', '$http_user_agent',
            '/members', 'Membership\x20Bot', '\x3F', '/wp\-json', '/checkout', 'fastcgi_cache_key',
            '$upstream_status:$upstream_http_x_wps_cache', '"200:MISS" 0;', '"200:HIT" 0;',
            'fastcgi_cache_bypass', 'fastcgi_no_cache', '$wpsc_skip_response;',
        ] as $text) {
            $this->assertContains($text, $recipe);
        }
        foreach (['bad $value', '200:STALE', 'fastcgi_ignore_headers', 'public, immutable', 'HEAD 0;'] as $text) {
            $this->assertFalse(str_contains($recipe, $text));
        }
        $apache = (new ServerConfigGenerator())->apacheStaticAssets();
        $this->assertContains('access plus 1 day', $apache);
        $this->assertFalse(str_contains($apache, 'Header set Cache-Control'));
    }
}
