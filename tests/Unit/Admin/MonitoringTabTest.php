<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Admin;

use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Admin\Settings\Tabs\MonitoringTab;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class MonitoringTabTest extends TestCase
{
    private function render(): string
    {
        require_once __DIR__ . '/view-functions.php';
        ob_start();
        try {
            (new MonitoringTab())->render(new SettingsRenderer(new Settings(['enable_metrics' => false])));
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testMissingHistoryDoesNotImplyFailuresOrZeroLatency(): void
    {
        $html = $this->render();
        $this->assertContains('No visitor samples yet', $html);
        $this->assertContains('No uptime checks yet', $html);
        $this->assertContains('id="wpsc-run-lab"', $html);
        $this->assertFalse(str_contains($html, 'Successful checks'));
    }

    public function testMonitoringUsesAvailableReadingsEvenWithDashboardMetricsOff(): void
    {
        update_option('wpsc_rum_metrics', [
            ['cls' => 0, 'lcp' => 1500], ['cls' => 0, 'lcp' => 1300],
            ['cls' => 0, 'lcp' => 1200], ['cls' => .8, 'lcp' => 2200],
        ]);
        update_option('wpsc_uptime_history', [['status' => 200], ['status' => 0, 'duration_ms' => 181]]);
        $html = $this->render();
        $this->assertContains('4 sampled visits', $html);
        $this->assertContains('1,500 ms', $html);
        $this->assertContains('<dd>0.000</dd>', $html);
        $this->assertContains('0 samples', $html);
        $this->assertContains('<dd>—</dd>', $html);
        $this->assertContains('50.0%', $html);
        $this->assertContains('No response', $html);
        $this->assertContains('181 ms', $html);
        $this->assertFalse(get_transient(MetricsCollector::CACHE_KEY));
    }
}
