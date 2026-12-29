<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use WPSCache\Admin\Settings\SettingsHistory;
use WPSCache\Admin\Settings\SettingValues;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Config\Settings;

final class SettingsTransferController
{
    private const array MINIFY = ['css_minify' => true, 'js_minify' => true, 'html_minify' => true];
    private const array PRESETS = [
        'safe' => self::MINIFY + ['js_defer' => false, 'js_delay' => false, 'css_async' => false],
        'balanced' => self::MINIFY + [
            'js_defer' => true, 'js_delay' => false, 'css_async' => false, 'media_lazy_backgrounds' => true,
        ],
        'aggressive' => self::MINIFY + [
            'js_defer' => true, 'js_defer_inline' => true, 'js_delay' => true, 'css_async' => true,
            'remove_unused_css' => true, 'media_lazy_backgrounds' => true,
        ],
    ];

    public function boot(): void
    {
        add_action('admin_post_wpsc_export_settings', [$this, 'export']);
        add_action('admin_post_wpsc_import_settings', [$this, 'import']);
        add_action('admin_post_wpsc_apply_preset', [$this, 'preset']);
        add_action('admin_post_wpsc_rollback_settings', [$this, 'rollback']);
    }

    public function export(): never
    {
        AdminRequest::authorize('wpsc_export_settings');
        $settings = get_option(Settings::OPTION, Settings::defaults());
        $payload = wp_json_encode([
            'format' => 'wps-cache-settings',
            'version' => WPSC_VERSION,
            'exported_at' => gmdate(DATE_ATOM),
            'settings' => is_array($settings) ? SettingValues::withoutSecrets(array_intersect_key($settings, Settings::defaults())) : Settings::defaults(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="wps-cache-settings-' . gmdate('Y-m-d') . '.json"');
        echo $payload;
        exit;
    }

    public function import(): never
    {
        AdminRequest::authorize('wpsc_import_settings');
        $file = $_FILES['settings_file']['tmp_name'] ?? '';
        $content = is_string($file) && is_uploaded_file($file) ? file_get_contents($file) : false;
        $payload = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($payload) || ($payload['format'] ?? '') !== 'wps-cache-settings' || !is_array($payload['settings'] ?? null)) {
            $this->redirect('Invalid settings file.');
        }
        // update_option invokes the same registered sanitizer as the settings form.
        update_option(Settings::OPTION, $payload['settings']);
        $this->redirect('Settings imported.', false);
    }

    public function preset(): never
    {
        AdminRequest::authorize('wpsc_apply_preset');
        $name = $_POST['preset'] ?? 'balanced';
        if (!is_string($name) || !isset(self::PRESETS[$name])) {
            $this->redirect('Unknown preset.');
        }
        update_option(Settings::OPTION, self::PRESETS[$name] + ['settings_preset' => $name]);
        $this->redirect(ucfirst($name) . ' preset applied.', false);
    }

    public function rollback(): never
    {
        AdminRequest::authorize('wpsc_rollback_settings');
        if (!SettingsHistory::restoreLatest()) {
            $this->redirect('No valid settings snapshot could be restored.');
        }
        $this->redirect('Previous settings restored.', false);
    }

    private function redirect(string $message, bool $error = true): never
    {
        $notices = new NoticeManager();
        $issues = get_settings_errors(Settings::OPTION);
        if ($error || $issues === []) {
            $notices->add($message, $error ? 'error' : 'success');
        }
        foreach ($issues as $issue) {
            $notices->add($issue['message'], $issue['type']);
        }
        wp_safe_redirect(admin_url('admin.php?page=wps-cache&tab=tools'));
        exit;
    }
}
