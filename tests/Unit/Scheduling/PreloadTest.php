<?php

declare(strict_types=1);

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
        $this->assertTrue(wp_next_scheduled(PreloadScheduler::BATCH_HOOK) !== false);
        $scheduler->processBatch();
        $this->assertSame([home_url('/'), home_url('/a')], array_column(WPTestState::$remoteRequests, 'url'));
        $this->assertFalse(get_option('wpsc_preload_queue'));
        $scheduler->runPreload();
        $scheduler->unschedule();
        $this->assertFalse(get_option('wpsc_preload_queue'));
        $this->assertSame([], WPTestState::$scheduled);
    }

    private function xml(string $body): array
    {
        return ['response' => ['code' => 200], 'body' => $body];
    }
}
