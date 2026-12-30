<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Monitoring;

use WPSCache\Config\Settings;
use WPSCache\Monitoring\PerformanceMonitor;
use WPSCache\Monitoring\RumStore;
use WPSCache\Tests\Framework\TestCase;

final class PerformanceMonitorTest extends TestCase
{
    public function testLoopbackHonoursThePageCacheAndDoesNotInventHits(): void
    {
        $monitor = new PerformanceMonitor(new Settings([]));
        foreach (['HIT', 'STALE', 'MISS', ''] as $status) {
            \WPTestState::$remoteRequests = [];
            \WPTestState::$responses[home_url('/')] = [
                'response' => ['code' => 200], 'body' => 'page', 'headers' => ['x-wps-cache' => $status],
            ];
            $data = $monitor->runLabTest()->get_data();
            $this->assertSame($status, $data['cache_status']);
            $this->assertSame(4, $data['bytes']);
            $this->assertSame($status === 'MISS' ? 2 : 1, count(\WPTestState::$remoteRequests));
            $this->assertSame($status === 'MISS' ? 'MISS' : null, $data['initial']['cache_status'] ?? null);
            foreach (\WPTestState::$remoteRequests as $request) {
                $this->assertSame(home_url('/'), $request['url']);
                $this->assertFalse(isset($request['args']['headers']['Cache-Control']));
                $this->assertFalse(isset($request['args']['cookies']));
            }
        }
    }

    public function testFailedHomepageIsNotRetried(): void
    {
        $monitor = new PerformanceMonitor(new Settings([]));
        \WPTestState::$responses[home_url('/')] = [
            'response' => ['code' => 503], 'headers' => ['x-wps-cache' => 'MISS'],
        ];
        $this->assertSame(503, $monitor->runLabTest()->get_data()['status']);
        $this->assertSame(1, count(\WPTestState::$remoteRequests));
    }

    public function testParsesLighthouseMetricsAndSortsRealOpportunitySavings(): void
    {
        $result = PerformanceMonitor::parsePageSpeedResult([
            'lighthouseResult' => [
                'fetchTime' => '2026-08-15T00:00:00Z',
                'categories' => ['performance' => ['score' => 0.91]],
                'audits' => [
                    'first-contentful-paint' => ['numericValue' => 800],
                    'largest-contentful-paint' => ['numericValue' => 1200],
                    'speed-index' => ['numericValue' => 900],
                    'total-blocking-time' => ['numericValue' => 40],
                    'cumulative-layout-shift' => ['numericValue' => 0.02],
                    'unused-css-rules' => ['title' => 'Reduce unused CSS', 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 320]],
                    'render-blocking-resources' => ['title' => 'Eliminate render blocking', 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 540]],
                ],
            ],
        ], 'desktop');

        $this->assertSame(91, $result['performance_score']);
        $this->assertSame(1200, $result['metrics']['lcp_ms']);
        $this->assertSame('render-blocking-resources', $result['opportunities'][0]['id']);
        $this->assertSame(540, $result['opportunities'][0]['savings_ms']);
    }

    public function testLighthouseInsightsKeepTheLargestTimeEstimateAndDistinguishMissingScores(): void
    {
        $result = PerformanceMonitor::parsePageSpeedResult(['lighthouseResult' => [
            'audits' => [
                'render-blocking-insight' => ['metricSavings' => ['FCP' => 80, 'LCP' => 120]],
                'layout-shift-insight' => ['metricSavings' => ['CLS' => 0.2]],
                'cumulative-layout-shift' => ['numericValue' => '0.04'],
            ],
        ]], 'mobile');
        $this->assertSame(null, $result['performance_score']);
        $this->assertSame(0.04, $result['metrics']['cls']);
        $this->assertSame(1, count($result['opportunities']));
        $this->assertSame(120, $result['opportunities'][0]['savings_ms']);
    }

    public function testLabRequestKeepsCredentialsOutOfUrlsAndFailures(): void
    {
        $monitor = new PerformanceMonitor(new Settings(['pagespeed_api_key' => 'fixture-only']));
        $this->assertTrue(is_wp_error($monitor->runLabTest()));
        ['url' => $url, 'args' => $args] = \WPTestState::$remoteRequests[0];
        $this->assertFalse(str_contains($url, 'fixture-only'));
        $this->assertSame('fixture-only', $args['headers']['X-Goog-Api-Key']);
        $this->assertSame(0, $args['redirection']);
        foreach ([
            [403, ['error' => ['message' => 'fixture-only']]],
            [200, ['lighthouseResult' => ['runtimeError' => ['code' => 'NO_FCP', 'message' => 'fixture-only']]]],
        ] as [$code, $payload]) {
            \WPTestState::$responses[$url] = ['response' => ['code' => $code], 'body' => json_encode($payload)];
            $failure = $monitor->runLabTest();
            $this->assertTrue(is_wp_error($failure));
            $this->assertFalse(str_contains($failure->get_error_message(), 'fixture-only'));
        }
        \WPTestState::$responses[$url] = [
            'response' => ['code' => 200],
            'body' => '{"lighthouseResult":{"categories":{"performance":{"score":0}}}}',
        ];
        $this->assertSame(0, $monitor->runLabTest()->get_data()['performance_score']);
    }

    public function testUptimeBoundsHistoryAndSendsOnlyConfiguredHeartbeat(): void
    {
        (new PerformanceMonitor(new Settings()))->checkUptime();
        $this->assertSame([], \WPTestState::$remoteRequests);
        update_option('wpsc_uptime_history', array_fill(0, 1000, ['status' => 200]));
        \WPTestState::$responses[home_url('/')] = ['response' => ['code' => 503]];
        $monitor = new PerformanceMonitor(new Settings(['uptime_monitor' => true, 'uptime_heartbeat_url' => 'https://heartbeat.example.test/']));
        $monitor->checkUptime();
        $history = get_option('wpsc_uptime_history');
        $this->assertSame(1000, count($history));
        $this->assertSame(503, $history[999]['status']);
        [$check, $heartbeat] = \WPTestState::$remoteRequests;
        $this->assertSame(1024, $check['args']['limit_response_size']);
        $this->assertSame('https://heartbeat.example.test/', $heartbeat['url']);
        $this->assertFalse($heartbeat['args']['blocking']);
        $this->assertSame(0, $heartbeat['args']['redirection']);
        $this->assertSame(503, json_decode($heartbeat['args']['body'], true)['status']);
    }

    public function testRumKeepsOnlyRecentPathsAndDeduplicatedLocalImages(): void
    {
        $store = new RumStore(new Settings(['metrics_retention' => 1]));
        update_option('wpsc_rum_metrics', [['time' => time() - 2 * DAY_IN_SECONDS]]);
        $store->record([
            'url' => '/news?email=private',
            'lcp' => 500000,
            'lcp_url' => home_url('/hero.jpg?test=1'),
            'above_fold' => [
                home_url('/hero.jpg'), home_url('/hero.jpg?x'), 'https://foreign.test/a',
                'https://example.test:8443/other-service.jpg', 'http://example.test/insecure.jpg', [],
            ],
        ]);
        $metrics = get_option('wpsc_rum_metrics');
        $this->assertSame(1, count($metrics));
        $this->assertSame('/news', $metrics[0]['url']);
        $this->assertSame(120000.0, $metrics[0]['lcp']);
        $this->assertSame('/hero.jpg', $metrics[0]['lcp_url']);
        $this->assertSame(['/hero.jpg'], get_option('wpsc_above_fold_images')['/news']['images']);
    }

    public function testRumKeepsZeroLayoutShiftAndBoundsStoredHistory(): void
    {
        $store = new RumStore(new Settings());
        $this->assertFalse($store->record(['lcp' => '1e999', 'inp' => [], 'ttfb' => -5]));
        $this->assertFalse(get_option('wpsc_rum_metrics'));
        update_option('wpsc_rum_metrics', array_fill(0, 10000, ['time' => time(), 'lcp' => 25]));
        $this->assertTrue($store->record(['url' => '/caf%C3%A9?private', 'cls' => 0]));
        $samples = get_option('wpsc_rum_metrics');
        $this->assertSame(10000, count($samples));
        $this->assertSame('/caf%C3%A9', $samples[9999]['url']);
        $this->assertSame(0.0, $samples[9999]['cls']);
        $this->assertFalse(isset($samples[9999]['inp']));
    }

    public function testBeaconSkipsSignedInVisitors(): void
    {
        \WPTestState::$loggedIn = true;
        $monitor = new PerformanceMonitor(new Settings(['rum_enable' => true]));
        $monitor->boot();
        ob_start();
        try {
            do_action('wp_footer');
            $this->assertSame('', ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testMalformedRumTokenIsRejectedWithoutWritingData(): void
    {
        $monitor = new PerformanceMonitor(new Settings(['rum_enable' => true]));
        $response = $monitor->recordRum(new class {
            public function get_param(string $name): array { return []; }
        });
        $this->assertTrue(is_wp_error($response));
        $this->assertSame(403, $response->data['status']);
        $this->assertFalse(get_option('wpsc_rum_metrics'));
    }
}
