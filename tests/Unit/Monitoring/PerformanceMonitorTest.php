<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Monitoring;

use WPSCache\Monitoring\PerformanceMonitor;
use WPSCache\Tests\Framework\TestCase;

final class PerformanceMonitorTest extends TestCase
{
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

    public function testRumKeepsOnlyRecentPathsAndDeduplicatedLocalImages(): void
    {
        $store = new \WPSCache\Monitoring\RumStore(new \WPSCache\Config\Settings(['metrics_retention' => 1]));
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

    public function testMalformedRumTokenIsRejectedWithoutWritingData(): void
    {
        $monitor = new PerformanceMonitor(new \WPSCache\Config\Settings(['rum_enable' => true]));
        $response = $monitor->recordRum(new class {
            public function get_param(string $name): array { return []; }
        });
        $this->assertTrue(is_wp_error($response));
        $this->assertSame(403, $response->data['status']);
        $this->assertFalse(get_option('wpsc_rum_metrics'));
    }
}
