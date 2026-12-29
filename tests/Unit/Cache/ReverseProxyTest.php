<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use WPSCache\Cache\ReverseProxy\NginxCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class ReverseProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Infrastructure/server-functions.php';
    }

    public function testTaggedPublicResponsesDoNotOverrideSiteCacheControl(): void
    {
        WPTestState::$singular = true;
        WPTestState::$options['headers'] = ['Cache-Control: public, max-age=3600'];
        $cache = new VarnishCache(new Settings(), defaultTtl: 3600);
        $cache->boot();
        do_action('template_redirect');
        $this->assertSame(['X-Cache-Tags: global,post-7,term-3'], WPTestState::$options['sent']);
        $cache->purgePost(7);
        $tags = array_map(static fn(array $request): string => $request['args']['headers']['X-Purge-Tags'], WPTestState::$remoteRequests);
        $this->assertSame(['post-7', 'archive', 'term-3'], $tags);
    }

    public function testVarnishRespectsPrivatePagesAndSiteExclusions(): void
    {
        $cache = new VarnishCache(new Settings(['excluded_urls' => ['/members'], 'cache_bypass_user_agents' => ['CheckBot']]));
        $server = $_SERVER;
        foreach ([
            ['REQUEST_METHOD' => 'POST'], ['HTTP_COOKIE' => 'wp-postpass_=token'],
            ['HTTP_X_WP_NONCE' => 'token'], ['REQUEST_URI' => '/members/posts/'],
            ['REQUEST_URI' => '/?preview=true'], ['HTTP_USER_AGENT' => 'checkbot/2'],
        ] as $values) {
            $_SERVER = $values + $server;
            $cache->addCacheHeaders();
        }
        $_SERVER = $server;
        WPTestState::$checkout = true;
        do_action('wp');
        $cache->addCacheHeaders();
        WPTestState::$checkout = false;
        WPTestState::$options['headers'] = ['Cache-Control: private, no-store'];
        $cache->addCacheHeaders();
        $this->assertSame(array_fill(0, 8, 'X-Do-Not-Cache: true'), WPTestState::$options['sent']);
    }

    public function testPurgeHooksUseSiteHostAndRejectForeignAndWildcardTargets(): void
    {
        $settings = new Settings(['nginx_host' => '::1', 'nginx_purge_path' => '/clear']);
        $nginx = new NginxCache($settings);
        $varnish = new VarnishCache($settings);
        $nginx->boot();
        $varnish->boot();
        $_SERVER['HTTP_HOST'] = 'another.test';
        foreach (['https://other.test/', '//other.test/path', '/*', '/%2A', '/%0a', '/a/../'] as $url) {
            do_action('wpsc_cache_url_cleared', $url, true);
        }
        $this->assertSame([], WPTestState::$remoteRequests);
        do_action('wpsc_cache_url_cleared', home_url('/news/item/'), true);
        $nginx->purge();
        $varnish->purge();
        $this->assertSame([
            'http://[::1]:80/clear?path=%2Fnews%2Fitem%2F', 'http://127.0.0.1:6081/news/item/',
            'http://[::1]:80/clear?path=%2F%2A', 'http://127.0.0.1:6081/',
        ], array_column(WPTestState::$remoteRequests, 'url'));
        foreach (WPTestState::$remoteRequests as $request) {
            $this->assertSame('example.test', $request['args']['headers']['Host']);
            $this->assertSame('PURGE', $request['args']['method']);
            $this->assertSame(0, $request['args']['redirection']);
            $this->assertFalse($request['args']['blocking']);
        }
        $this->assertSame('.*', WPTestState::$remoteRequests[3]['args']['headers']['X-Purge-Tags']);
    }

    public function testInvalidProxyConfigurationNeverSendsARequest(): void
    {
        (new NginxCache(new Settings(['nginx_purge_path' => '/clear?path=/'])))->purge();
        (new NginxCache(new Settings(['nginx_host' => 'example.test@other.test'])))->purge();
        (new VarnishCache(new Settings(), 'localhost', 70000))->purge();
        $this->assertSame([], WPTestState::$remoteRequests);
    }
}
