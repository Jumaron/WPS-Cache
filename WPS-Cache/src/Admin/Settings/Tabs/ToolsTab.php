<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Infrastructure\Filesystem\WriteAccess;
use WPSCache\Admin\Settings\SettingsHistory;

final readonly class ToolsTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $history = SettingsHistory::snapshots();
        $renderer->formStart();
        $renderer->renderCard('Test mode', 'Preview risky optimizations before making them public.', static function () use ($renderer): void {
            $renderer->renderToggle('optimization_safe_mode', 'Enable optimization test mode', 'Risky HTML and asset transformations only run with a signed preview link.');
            $renderer->renderConditionalGroup(['optimization_safe_mode' => ['1']], static function (): void {
                $preview = wp_nonce_url(home_url('/'), 'wpsc_optimization_preview', 'wpsc_preview');
                echo '<div class="wpsc-context-action"><p>Only you can open this signed preview. Public visitors continue to receive the current configuration.</p><a class="wpsc-btn-secondary" target="_blank" rel="noopener" href="' . esc_url($preview) . '">Open signed preview <span class="dashicons dashicons-external" aria-hidden="true"></span></a></div>';
            }, 'all', 'Optimization preview');
        }, 'dashicons-visibility');
        $renderer->formEnd();
        $renderer->renderCard('Presets and rollback', 'Preset changes and normal saves retain the previous ten configurations.', static function () use ($history): void {
            echo '<div class="wpsc-action-grid">';
            foreach (['safe', 'balanced', 'aggressive'] as $preset) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('wpsc_apply_preset');
                echo '<input type="hidden" name="action" value="wpsc_apply_preset"><input type="hidden" name="preset" value="' . esc_attr($preset) . '"><button class="wpsc-btn-secondary" type="submit">' . esc_html(ucfirst($preset)) . '</button></form>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('wpsc_rollback_settings');
            echo '<input type="hidden" name="action" value="wpsc_rollback_settings"><button class="wpsc-btn-secondary" type="submit" ' . ($history !== [] ? '' : 'disabled') . '>Rollback latest (' . esc_html((string) count($history)) . ')</button></form></div>';
        }, 'dashicons-backup');
        $renderer->renderCard('Import and export', 'Secrets are omitted from exports and retained when an import leaves them blank.', static function (): void {
            ?>
            <div class="wpsc-action-grid">
                <a class="wpsc-btn-secondary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wpsc_export_settings'), 'wpsc_export_settings')); ?>">Export JSON</a>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('wpsc_import_settings'); ?>
                    <input type="hidden" name="action" value="wpsc_import_settings"><input type="file" name="settings_file" accept="application/json,.json" required>
                    <button class="wpsc-btn-secondary" type="submit">Import JSON</button>
                </form>
            </div>
            <?php
        }, 'dashicons-migrate');
        $renderer->renderCard('Environment diagnostics', 'Conditional features report their real server support.', static function (): void {
            $checks = [
                'Cache directory writable' => is_dir(WPSC_CACHE_DIR) && WriteAccess::allows(WPSC_CACHE_DIR),
                'PHP Redis' => extension_loaded('redis'),
                'PHP Memcached' => extension_loaded('memcached'),
                'Imagick or GD' => extension_loaded('imagick') || extension_loaded('gd'),
                'Brotli encoder' => function_exists('brotli_compress'),
                'FontTools pyftsubset' => defined('WPSC_PYFTSUBSET_BINARY') && is_file((string) WPSC_PYFTSUBSET_BINARY),
                'WP-CLI loaded' => defined('WP_CLI') && WP_CLI,
                'Multisite' => is_multisite(),
            ];
            echo '<div class="wpsc-capability-grid">';
            foreach ($checks as $label => $ok) {
                echo '<div class="wpsc-capability"><strong>' . esc_html($label) . '</strong><span class="wpsc-status-pill ' . ($ok ? 'success' : 'warning') . '">' . ($ok ? 'Ready' : 'Not available') . '</span></div>';
            }
            echo '</div>';
        }, 'dashicons-info-outline');
        $renderer->renderCard('Developer interfaces', 'Stable entry points for themes, hosts, and optional providers.', static function (): void {
            echo '<p><code>FragmentCache::remember()</code>, <code>FragmentCache::placeholder()</code>, REST cache controls, <code>wp wps-cache</code>, and documented <code>wpsc_*</code> actions/filters are available. Built-in external adapters remain explicitly disabled until an administrator configures and enables them.</p>';
        }, 'dashicons-editor-code');
    }
}
