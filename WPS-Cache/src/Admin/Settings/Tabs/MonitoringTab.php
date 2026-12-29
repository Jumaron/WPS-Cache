<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class MonitoringTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $rum = get_option('wpsc_rum_metrics', []);
        $uptime = get_option('wpsc_uptime_history', []);
        $renderer->formStart();
        $renderer->renderCard('Real-user metrics', 'Stores a 10% anonymous local sample; no full URLs, IPs, cookies, or user IDs are recorded.', static function () use ($renderer): void {
            $renderer->renderToggle('enable_metrics', 'Enable dashboard metrics', 'Collect local cache and environment statistics.');
            $renderer->renderToggle('rum_enable', 'Collect Core Web Vitals', 'LCP, CLS, INP, and TTFB are sent to this WordPress installation.');
            $renderer->renderConditionalGroup(['rum_enable' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('metrics_retention', 'Sample retention', 'Days before old real-user samples are pruned.', 'number', ['min' => 1, 'max' => 365]);
            }, 'all', 'Real-user monitoring settings');
        }, 'dashicons-chart-area');
        $renderer->renderCard('Availability', 'WordPress cron performs a local loopback health check.', static function () use ($renderer): void {
            $renderer->renderToggle('uptime_monitor', 'Enable uptime checks', 'Records HTTP status and response time locally.');
            $renderer->renderConditionalGroup(['uptime_monitor' => ['1']], static function () use ($renderer): void {
                $renderer->renderRadioGroup('uptime_interval', 'Check interval', 'Cron timing depends on site traffic.', ['hourly' => 'Hourly', 'daily' => 'Daily']);
                $renderer->renderInput('uptime_heartbeat_url', 'External heartbeat URL', 'Optional HTTPS endpoint for a dead-man monitor. Leave blank to keep a saved URL.', 'password');
            }, 'all', 'Uptime monitoring settings');
        }, 'dashicons-heart');
        $renderer->renderCard('Lighthouse lab testing', 'Use the official PageSpeed Insights v5 API for browser-rendered Lighthouse data; without a key the tool retains its local HTTP timing fallback.', static function () use ($renderer): void {
            $renderer->renderInput('pagespeed_api_key', 'PageSpeed API key', 'Stored locally and omitted from exports.', 'password');
            $renderer->renderRadioGroup('pagespeed_strategy', 'Lab strategy', 'Choose the Lighthouse device profile.', ['mobile' => 'Mobile', 'desktop' => 'Desktop']);
        }, 'dashicons-performance');
        $renderer->formEnd();
        $renderer->renderCard('Current samples', 'Use the HTTP lab check for server timing; browser Core Web Vitals come from RUM.', static function () use ($rum, $uptime): void {
            echo '<p>RUM samples: <strong>' . esc_html((string) (is_array($rum) ? count($rum) : 0)) . '</strong> · Uptime checks: <strong>' . esc_html((string) (is_array($uptime) ? count($uptime) : 0)) . '</strong></p>';
            echo '<button type="button" id="wpsc-run-lab" class="wpsc-btn-primary">Run lab check</button><pre id="wpsc-lab-result" class="wpsc-code-box" aria-live="polite"></pre>';
        }, 'dashicons-performance');
    }
}
