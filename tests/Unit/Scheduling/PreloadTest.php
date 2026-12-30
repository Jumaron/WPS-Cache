<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

function get_sitemap_url(string $name): string
{
    return get_option('permalink_structure', '/%postname%/') === '' ? home_url('/?sitemap=index') : home_url('/wp-sitemap.xml');
}

namespace WPSCache\Tests\Unit\Scheduling;

use WPSCache\Cache\Page\DeviceClassifier;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Scheduling\PreloadScheduler;
use WPSCache\Scheduling\PreloadUrlProvider;
use WPSCache\Tests\Framework\TestCase;
use WPTestState;

final class PreloadTest extends TestCase
{
    public function testLiteSpeedTimeoutBudgetAndScopedConnectionReuse(): void
    {
        $server = $_SERVER;
        try {
            $_SERVER['SERVER_SOFTWARE'] = 'OpenLiteSpeed';
            $client = (new PreloadUrlProvider(new Settings(['cache_device_mode' => 'shared']), new SameOriginUrlGuard(home_url('/'))))->client();
            $url = home_url('/slow/');
            $this->assertSame('', $client->sitemap('https://other.example/map.xml', 5));
            $this->assertSame([], WPTestState::$remoteRequests);
            WPTestState::$responses[$url] = new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
            $this->assertSame(['desktop' => 0], $client->warm($url, 10));
            $args = array_column(WPTestState::$remoteRequests, 'args');
            $pooled = defined('CURL_LOCK_DATA_CONNECT') && function_exists('curl_share_init') && function_exists('curl_exec');
            $this->assertSame($pooled ? [2, 8] : [10], array_column($args, 'timeout'));
            foreach ($args as $request) {
                $this->assertSame([], $request['cookies']);
                $this->assertSame(0, $request['redirection']);
                if ($pooled) {
                    $this->assertSame('keep-alive', $request['headers']['Connection']);
                }
            }
            WPTestState::$responses[$url] = new \WP_Error('http_request_failed', 'Certificate verification failed');
            $this->assertSame(['desktop' => 0], $client->warm($url));
            WPTestState::$responses[$url] = ['response' => ['code' => 503]];
            $this->assertSame(['desktop' => 503], $client->warm($url));
            $this->assertSame(count($args) + 2, count(WPTestState::$remoteRequests));
            $this->assertSame([], WPTestState::$hooks['http_api_curl'][10] ?? []);
        } finally {
            $_SERVER = $server;
        }
    }

    public function testFailedEarlyBatchDoesNotAdvanceTheLastSuccessfulPreload(): void
    {
        $scheduler = new PreloadScheduler(new SameOriginUrlGuard(home_url('/')), new Settings([
            'preload_batch_size' => 1, 'preload_source' => 'wordpress', 'cache_device_mode' => 'shared',
        ]));
        WPTestState::$permalinks = [1 => home_url('/ok')];
        WPTestState::$responses[home_url('/')] = ['response' => ['code' => 503]];
        update_option('wpsc_last_preload', 'previous');
        $scheduler->runPreload();
        $scheduler->processBatch();
        $this->assertSame('previous', get_option('wpsc_last_preload'));
        $this->assertFalse(get_option('wpsc_preload_queue'));
        WPTestState::$responses = [];
        $scheduler->runPreload();
        $scheduler->processBatch();
        $this->assertSame(current_time('mysql'), get_option('wpsc_last_preload'));
    }

    public function testPlainPermalinksAndExclusionsApplyToDiscoveryAndDirectRequests(): void
    {
        update_option('permalink_structure', '');
        $root = home_url('/?sitemap=index');
        $map = home_url('/?sitemap=posts');
        WPTestState::$responses = [
            $root => $this->xml("<sitemapindex><loc>$map</loc><loc>https://example.test/?sitemap=users&amp;paged=1</loc></sitemapindex>"),
            $map => $this->xml('<urlset><loc>https://example.test/?p=12</loc><loc>https://example.test/checkout/</loc>'
                . '<loc>https://example.test/?add-to-cart=7</loc><loc>https://example.test/wp-login.php</loc></urlset>'),
        ];
        $settings = new Settings(['excluded_urls' => ['/checkout/'], 'bloat_disable_user_enumeration' => true]);
        $provider = new PreloadUrlProvider($settings, new SameOriginUrlGuard(home_url('/')));
        $this->assertSame([home_url('/'), home_url('/?p=12')], $provider->discover());
        foreach (['/checkout/', '/wp-admin/', '/wp-cron.php', '/?preview=true', '/?wc-ajax=1', '/?s=search'] as $path) {
            $this->assertSame([], $provider->client()->warm(home_url($path)));
        }
        $this->assertSame([$root, $map], array_column(WPTestState::$remoteRequests, 'url'));
    }

    public function testPreloadSkipsAuthorSitemapsOnlyWhenArchivesRedirect(): void
    {
        $root = home_url('/wp-sitemap.xml');
        $users = home_url('/wp-sitemap-users-1.xml');
        $author = home_url('/author/example/');
        WPTestState::$responses = [
            $root => $this->xml("<sitemapindex><loc>$users</loc></sitemapindex>"),
            $users => $this->xml("<urlset><loc>$author</loc></urlset>"),
        ];
        $guard = new SameOriginUrlGuard(home_url('/'));
        foreach ([true, false] as $redirect) {
            $settings = new Settings(['preload_source' => 'sitemap', 'bloat_disable_user_enumeration' => $redirect]);
            $provider = new PreloadUrlProvider($settings, $guard);
            $this->assertSame($redirect ? [home_url('/')] : [home_url('/'), $author], $provider->discover());
        }
    }

    public function testIndexFollowsNumberedWordPressSitemapsOnceAndDeduplicatesBeforeLimit(): void
    {
        $root = home_url('/wp-sitemap.xml');
        $child = home_url('/wp-sitemap-posts-post-1.xml');
        $other = home_url('/extra.xml');
        WPTestState::$responses = [
            $root => $this->xml("<sitemapindex><loc>$root</loc><loc>$child</loc><loc>$child</loc><loc>$other</loc></sitemapindex>"),
            $child => $this->xml('<urlset><loc>https://other.test/x</loc><loc>https://example.test/</loc>'
                . '<loc>https://example.test/a</loc><loc>https://example.test/a</loc>'
                . '<loc>https://example.test/b?a=1&amp;b=2</loc></urlset>'),
        ];
        $provider = new PreloadUrlProvider(new Settings(), new SameOriginUrlGuard(home_url('/')));
        $this->assertSame([], $provider->discover(0));
        $this->assertSame([home_url('/'), home_url('/a'), home_url('/b?a=1&b=2')], $provider->discover(3));
        $this->assertSame([$root, $child], array_column(WPTestState::$remoteRequests, 'url'));
    }

    public function testFallbackAndAllDeviceModesUseOnlySameOriginTargets(): void
    {
        WPTestState::$permalinks = [1 => home_url('/a'), 2 => 'https://other.test/b'];
        foreach (['shared' => [''], 'mobile' => ['', '-mobile'], 'tablet' => ['', '-mobile', '-tablet']] as $mode => $expected) {
            $provider = new PreloadUrlProvider(new Settings(['cache_device_mode' => $mode]), new SameOriginUrlGuard(home_url('/')));
            $this->assertSame([home_url('/'), home_url('/a')], $provider->discover());
            WPTestState::$remoteRequests = [];
            $client = $provider->client();
            $this->assertSame([], $client->warm('https://other.test/a'));
            $client->warm(home_url('/a'));
            $variants = [];
            foreach (WPTestState::$remoteRequests as $request) {
                $this->assertSame(0, $request['args']['redirection']);
                $this->assertSame(1, $request['args']['limit_response_size']);
                $this->assertFalse($request['args']['decompress']);
                $variants[] = DeviceClassifier::suffix($request['args']['headers']['User-Agent'], $mode);
            }
            $this->assertSame($expected, $variants);
        }
    }

    public function testBatchResumesAtCursorAndDeactivationCancelsQueuedWork(): void
    {
        $scheduler = new PreloadScheduler(new SameOriginUrlGuard(home_url('/')), new Settings([
            'preload_batch_size' => 1, 'preload_source' => 'wordpress', 'cache_device_mode' => 'shared',
        ]));
        WPTestState::$permalinks = [1 => home_url('/a')];
        $scheduler->updateSchedule([]);
        $scheduler->runPreload();
        $this->assertSame(1, get_option('wpsc_preload_queue')['cursor']);
        $this->assertFalse(isset(get_option('wpsc_preload_queue')['urls']));
        $this->assertSame([home_url('/'), home_url('/a')], get_option('wpsc_preload_urls')['urls']);
        $this->assertTrue(wp_next_scheduled(PreloadScheduler::BATCH_HOOK) !== false);
        $scheduler->runPreload();
        $this->assertSame(1, count(WPTestState::$remoteRequests));
        $scheduler->processBatch();
        $this->assertSame([home_url('/'), home_url('/a')], array_column(WPTestState::$remoteRequests, 'url'));
        $this->assertFalse(get_option('wpsc_preload_queue'));
        $this->assertFalse(get_option('wpsc_preload_urls'));
        $scheduler->runPreload();
        $scheduler->unschedule();
        $this->assertFalse(get_option('wpsc_preload_queue'));
        $this->assertSame([], WPTestState::$scheduled);
    }

    public function testDatabaseDiscoveryContinuesPastFilteredAndDuplicatePermalinks(): void
    {
        WPTestState::$permalinks = array_fill(1, 250, home_url('/duplicate/'));
        WPTestState::$permalinks[] = 'https://other.example/';
        WPTestState::$permalinks[] = home_url('/last/');
        $provider = new PreloadUrlProvider(new Settings(['preload_source' => 'wordpress']), new SameOriginUrlGuard(home_url('/')));
        $this->assertSame([home_url('/'), home_url('/duplicate/'), home_url('/last/')], $provider->discover());
        $this->assertSame([], WPTestState::$remoteRequests);
    }

    public function testSitemapsHandleCdataWithoutDecodingItTwice(): void
    {
        WPTestState::$responses[home_url('/wp-sitemap.xml')] = $this->xml(
            '<urlset><url><loc><![CDATA[https://example.test/a?filter=A&B=1]]></loc>'
            . '<image:loc>https://example.test/ignore.jpg</image:loc></url></urlset>',
        );
        $provider = new PreloadUrlProvider(new Settings(), new SameOriginUrlGuard(home_url('/')));
        $this->assertSame([home_url('/'), home_url('/a?filter=A&B=1')], $provider->discover());
    }

    public function testAStaleCursorCannotWarmUrlsFromANewGeneration(): void
    {
        $scheduler = new PreloadScheduler(new SameOriginUrlGuard(home_url('/')));
        update_option('wpsc_preload_queue', ['id' => 'old', 'cursor' => 1]);
        update_option('wpsc_preload_urls', ['id' => 'new', 'urls' => [home_url('/x/'), home_url('/y/')]]);
        $scheduler->processBatch();
        $this->assertSame([], WPTestState::$remoteRequests);
        $scheduler->updateSchedule(['html_cache' => false]);
        $this->assertFalse(get_option('wpsc_preload_queue'));
        $this->assertFalse(get_option('wpsc_preload_urls'));
    }

    public function testPreviousQueueFormatMigratesAtTheSavedCursorAndHonorsWorkerLock(): void
    {
        $scheduler = new PreloadScheduler(new SameOriginUrlGuard(home_url('/')), new Settings([
            'preload_batch_size' => 1, 'cache_device_mode' => 'shared',
        ]));
        update_option('wpsc_preload_queue', ['urls' => [home_url('/'), home_url('/second/'), home_url('/third/')], 'cursor' => 1]);
        if (!is_dir(WPSC_CACHE_DIR)) {
            mkdir(WPSC_CACHE_DIR, 0755, true);
        }
        $handle = fopen(WPSC_CACHE_DIR . 'preload-' . md5(home_url('/')) . '.lock', 'c');
        try {
            $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            $scheduler->processBatch();
            $this->assertSame([], WPTestState::$remoteRequests);
        } finally {
            fclose($handle);
        }
        $scheduler->processBatch();
        $this->assertSame(2, get_option('wpsc_preload_queue')['cursor']);
        $scheduler->processBatch();
        $this->assertSame([home_url('/second/'), home_url('/third/')], array_column(WPTestState::$remoteRequests, 'url'));
    }

    public function testDisabledCachingStopsLateRecurringAndBatchEvents(): void
    {
        foreach ([['html_cache' => false], ['preload_interval' => 'disabled']] as $settings) {
            $scheduler = new PreloadScheduler(new SameOriginUrlGuard(home_url('/')), new Settings($settings));
            update_option('wpsc_preload_queue', ['urls' => [home_url('/')]]);
            wp_schedule_single_event(10, PreloadScheduler::BATCH_HOOK);
            $scheduler->runPreload();
            $scheduler->processBatch();
            $this->assertSame([], WPTestState::$remoteRequests);
            $this->assertFalse(get_option('wpsc_preload_queue'));
            $this->assertSame([], WPTestState::$scheduled);
        }
    }

    private function xml(string $body): array
    {
        return ['response' => ['code' => 200], 'body' => $body];
    }
}
