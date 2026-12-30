<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Config\SettingsRepository;

final readonly class MonitoringTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        ['rum' => $rum, 'uptime' => $uptime] = MetricsCollector::monitoringSummary();
        // The lab route uses the effective network profile, while this form edits site preferences.
        $effective = is_multisite() ? (new SettingsRepository())->load() : $renderer->settings;
        $hasKey = $effective->string('pagespeed_api_key') !== '';
        $renderer->renderCard('Site performance', $hasKey
            ? 'Run a Lighthouse test with Google PageSpeed Insights using your saved settings.'
            : 'Measure how quickly your homepage responds to this server. After a cache miss, the check requests the page once more to verify caching.', static function (): void {
            ?>
            <button type="button" id="wpsc-run-lab" class="wpsc-btn-primary" aria-controls="wpsc-lab-result">Run lab check</button>
            <div id="wpsc-lab-result" aria-live="polite"></div>
            <?php
        }, 'delivery');
        $renderer->formStart();
        $renderer->renderCard('Real-user metrics', 'Keep dashboard statistics and visitor measurements on this WordPress site.', static function () use ($renderer, $rum): void {
            if ($rum['samples'] > 0) {
                ?>
                <dl class="wpsc-capability-grid">
                    <?php foreach (['lcp' => 'Main content (LCP)', 'cls' => 'Layout shift (CLS)', 'inp' => 'Responsiveness (INP)', 'ttfb' => 'First byte (TTFB)'] as $metric => $label):
                        $count = $rum[$metric . '_samples'];
                        $value = $rum[$metric . '_p75'];
                        $formatted = $value === null ? '—' : ($metric === 'cls' ? number_format_i18n($value, 3) : number_format_i18n($value) . ' ms');
                        ?>
                        <div class="wpsc-capability">
                            <dt><?php echo esc_html($label); ?><br><small><?php echo esc_html(number_format_i18n($count) . ($count === 1 ? ' sample' : ' samples')); ?></small></dt>
                            <dd><?php echo esc_html($formatted); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
                <p>These estimates cover <?php echo esc_html(number_format_i18n($rum['samples']) . ($rum['samples'] === 1 ? ' sampled visit' : ' sampled visits')); ?> across all devices. For each measure, at least 75% of recorded values were at or below the figure shown.</p>
                <?php
            } else {
                echo '<p>No visitor samples yet.</p>';
            }
            $renderer->renderToggle('enable_metrics', 'Enable dashboard metrics', 'Collect local cache and environment statistics.');
            $renderer->renderToggle('rum_enable', 'Estimate Core Web Vitals', 'Sample 10% of eligible signed-out visits until the page is first hidden. Samples include page and local image paths.');
            $renderer->renderConditionalGroup(['rum_enable' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('metrics_retention', 'Sample retention', 'Days before old real-user samples are pruned.', 'number', ['min' => 1, 'max' => 365]);
            }, 'all', 'Real-user monitoring settings');
        }, 'monitoring');
        $renderer->renderCard('Availability', 'WordPress checks the homepage from this server. A full outage can prevent scheduled checks from running.', static function () use ($renderer, $uptime): void {
            if ($uptime['checks'] > 0) {
                ?>
                <dl class="wpsc-capability-grid">
                    <div class="wpsc-capability"><dt>Uptime checks</dt><dd><?php echo esc_html(number_format_i18n($uptime['checks'])); ?></dd></div>
                    <div class="wpsc-capability"><dt>Successful checks</dt><dd><?php echo esc_html(number_format_i18n($uptime['availability'], 1)); ?>%</dd></div>
                    <div class="wpsc-capability"><dt>Last check</dt><dd><?php echo $uptime['last_status'] ? 'HTTP ' . esc_html((string) $uptime['last_status']) : 'No response'; ?></dd></div>
                    <div class="wpsc-capability"><dt>Last check duration</dt><dd><?php echo $uptime['last_duration_ms'] === null ? '—' : esc_html(number_format_i18n($uptime['last_duration_ms'])) . ' ms'; ?></dd></div>
                </dl>
                <?php
            } else {
                echo '<p>No uptime checks yet.</p>';
            }
            $renderer->renderToggle('uptime_monitor', 'Enable uptime checks', 'Records HTTP status and response time locally.');
            $renderer->renderConditionalGroup(['uptime_monitor' => ['1']], static function () use ($renderer): void {
                $renderer->renderRadioGroup('uptime_interval', 'Check interval', 'Cron timing depends on site traffic.', ['hourly' => 'Hourly', 'daily' => 'Daily']);
                $renderer->renderInput('uptime_heartbeat_url', 'External heartbeat URL', 'Send check results to an optional HTTPS endpoint. Leave blank to keep the saved URL.', 'password');
            }, 'all', 'Uptime monitoring settings');
        }, 'monitoring');
        $renderer->renderCard('Lighthouse lab testing', 'Add a Google PageSpeed Insights API key for browser tests. Without a key, the lab measures the local HTTP response.', static function () use ($renderer): void {
            $renderer->renderInput('pagespeed_api_key', 'PageSpeed API key', 'Stored locally and omitted from exports.', 'password');
            $renderer->renderRadioGroup('pagespeed_strategy', 'Lab strategy', 'Choose the Lighthouse device profile.', ['mobile' => 'Mobile', 'desktop' => 'Desktop']);
        }, 'delivery');
        $renderer->formEnd();
    }
}
