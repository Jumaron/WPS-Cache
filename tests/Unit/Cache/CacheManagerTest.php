<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cache;

use LogicException;
use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Cache\ReverseProxy\NginxCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Tests\Framework\TestCase;

final class CacheManagerTest extends TestCase
{
    public function testBootsAndPurgesRegisteredModules(): void
    {
        $module = new class implements Module, Purgeable {
            public int $boots = 0;
            public int $purges = 0;
            public function id(): string { return 'fake'; }
            public function boot(): void { $this->boots++; }
            public function purge(): void { $this->purges++; }
        };
        $manager = new CacheManager();
        $manager->register($module);

        $manager->boot();
        $manager->boot();
        $this->assertSame(1, $module->boots);
        $this->assertTrue($manager->clearContentCaches());
        $this->assertSame(1, $module->purges);
        $this->assertSame($module, $manager->get('fake'));
    }

    public function testFullPurgePreservesUnrelatedDatabaseTransients(): void
    {
        global $wpdb;
        set_transient('unrelated', 'active');
        set_transient('wpsc_stats_cache', 'old');
        $this->assertTrue((new CacheManager())->clearAllCaches());
        $this->assertSame('active', get_transient('unrelated'));
        $this->assertFalse(get_transient('wpsc_stats_cache'));
        $this->assertSame([], $wpdb->queries);
    }

    public function testPurgeSkipsAnObjectDriverIfAnotherPluginTookOverDuringTheRequest(): void
    {
        \WPTestState::$externalObjectCache = false;
        $driver = new class implements Module, Purgeable {
            public int $purges = 0;
            public function id(): string { return 'redis'; }
            public function boot(): void {}
            public function purge(): void { ++$this->purges; }
        };
        $manager = new CacheManager();
        $manager->register($driver);
        $this->assertTrue($manager->clearContentCaches());
        update_option('active_plugins', ['redis-cache/redis-cache.php']);
        $this->assertTrue($manager->clearContentCaches());
        $this->assertTrue($manager->clearAllCaches());
        $this->assertSame(1, $driver->purges);
    }

    public function testRejectsDuplicateModuleIdentifiers(): void
    {
        $module = static fn() => new class implements Module, Purgeable {
            public function id(): string { return 'duplicate'; }
            public function boot(): void {}
            public function purge(): void {}
        };
        $manager = new CacheManager();
        $manager->register($module());

        try {
            $manager->register($module());
        } catch (LogicException) {
            $this->assertTrue(true);
            return;
        }

        $this->assertTrue(false, 'Expected duplicate registration to throw.');
    }

    public function testTargetedPurgeRemovesOnlyTheMatchingVariants(): void
    {
        $manager = new CacheManager();
        $manager->register(new PageCache(new Settings()));
        $path = '/purge-' . bin2hex(random_bytes(5));
        $directory = WPSC_CACHE_DIR . 'html/example.test' . $path;
        mkdir($directory . '/child', 0755, true);
        $variants = ['index.html', 'index.html.lock', 'index-tablet.html.br', 'index-mobile-' . md5('a=1') . '.html.gz'];
        try {
            foreach ([...$variants, 'child/index.html', 'unrelated.txt'] as $name) {
                file_put_contents($directory . '/' . $name, 'content');
            }

            $this->assertFalse($manager->clearUrl('https://foreign.test' . $path));
            $this->assertTrue($manager->clearUrl(home_url($path)));
            foreach ($variants as $name) {
                $this->assertFalse(file_exists($directory . '/' . $name));
            }
            $this->assertFileExists($directory . '/child/index.html');
            $this->assertFileExists($directory . '/unrelated.txt');
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testArchivePurgeIncludesNumberedPagesOnly(): void
    {
        $path = '/archive-' . bin2hex(random_bytes(5));
        $directory = WPSC_CACHE_DIR . 'html/example.test' . $path;
        mkdir($directory . '/page/2', 0755, true);
        mkdir($directory . '/page/about', 0755, true);
        try {
            file_put_contents($directory . '/page/2/index.html', 'stale');
            file_put_contents($directory . '/page/about/index.html', 'child');
            $cache = new PageCache(new Settings());
            $this->assertTrue($cache->purgePagination(home_url($path)));
            $this->assertFalse(is_file($directory . '/page/2/index.html'));
            $this->assertFileExists($directory . '/page/about/index.html');
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testProxyPurgesUseConfiguredEndpointAndSiteHost(): void
    {
        $settings = new Settings(['nginx_host' => 'proxy.test', 'nginx_port' => 8080]);
        (new NginxCache($settings))->purgeUrl(home_url('/article?a=1'));
        $_SERVER['HTTP_HOST'] = 'untrusted.test';
        (new VarnishCache($settings))->purge();

        [$nginx, $varnish] = \WPTestState::$remoteRequests;
        $this->assertSame('http://proxy.test:8080/purge?path=%2Farticle', $nginx['url']);
        $this->assertSame('example.test', $varnish['args']['headers']['Host']);
        foreach ([$nginx, $varnish] as $request) {
            $this->assertSame('PURGE', $request['args']['method']);
            $this->assertFalse($request['args']['blocking']);
            $this->assertSame(0, $request['args']['redirection']);
        }
    }
}
