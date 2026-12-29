<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Admin;

use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class MetricsCollectorTest extends TestCase
{
    public function testFullReportCanExtendACachedDashboardWithoutRecountingFiles(): void
    {
        $collector = new MetricsCollector(new CacheManager(), new Settings(['html_cache' => false]));
        \WPTestState::$options['wpsc_rum_metrics'] = [
            ['lcp' => 42], ['lcp' => 4], ['lcp' => 10], ['lcp' => 7],
        ];
        \WPTestState::$options['wpsc_uptime_history'] = [
            ['status' => 200], ['status' => 301], ['status' => 500],
        ];

        $dashboard = $collector->getStats(includeMonitoring: false);
        $this->assertFalse(isset($dashboard['rum']));
        $this->assertSame(0, $dashboard['html']['files']);
        $this->assertSame($dashboard, get_transient(MetricsCollector::CACHE_KEY));
        $report = $collector->getStats();
        $this->assertSame(10.0, $report['rum']['lcp_p75']);
        $this->assertSame(66.667, $report['uptime']['availability']);
        $this->assertSame(500, $report['uptime']['last_status']);
        $this->assertSame($report, get_transient(MetricsCollector::CACHE_KEY));
    }

    public function testDisabledMetricsIgnoreAnyPreviouslyCachedReport(): void
    {
        set_transient(MetricsCollector::CACHE_KEY, ['html' => ['enabled' => true]]);
        $collector = new MetricsCollector(new CacheManager(), new Settings(['enable_metrics' => false]));
        $stats = $collector->getStats();
        $this->assertFalse($stats['html']['enabled']);
        $this->assertFalse($stats['redis']['enabled']);
    }
}
