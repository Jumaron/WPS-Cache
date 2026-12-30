<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use WPSCache\Admin\Settings\Recommendations;
use WPSCache\Admin\Settings\SettingsHistory;
use WPSCache\Admin\Settings\SettingValues;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\Settings;

final class SettingsTransferController
{
    private const int MAX_BYTES = 1_048_576;
    private const array BASE = [
        'css_minify' => true, 'js_minify' => true, 'html_minify' => true,
        'js_defer' => false, 'js_defer_inline' => false, 'js_delay' => false, 'css_async' => false,
        'remove_unused_css' => false, 'media_lazy_backgrounds' => false,
    ];
    private const array PRESETS = [
        'safe' => self::BASE,
        'balanced' => ['js_defer' => true, 'media_lazy_backgrounds' => true] + self::BASE,
        'aggressive' => [
            'js_defer' => true, 'js_defer_inline' => true, 'js_delay' => true, 'css_async' => true,
            'remove_unused_css' => true, 'media_lazy_backgrounds' => true,
        ] + self::BASE,
    ];

    public function boot(): void
    {
        add_action('admin_post_wpsc_export_settings', [$this, 'export']);
        add_action('admin_post_wpsc_import_settings', [$this, 'import']);
        add_action('admin_post_wpsc_apply_preset', [$this, 'preset']);
        add_action('admin_post_wpsc_apply_recommendations', [$this, 'recommendations']);
        add_action('admin_post_wpsc_rollback_settings', [$this, 'rollback']);
    }

    public function export(): never
    {
        AdminRequest::authorize('wpsc_export_settings');
        $settings = get_option(Settings::OPTION, Settings::defaults());
        $settings = is_array($settings) ? array_intersect_key($settings, Settings::defaults()) : [];
        $payload = wp_json_encode([
            'format' => 'wps-cache-settings',
            'version' => WPSC_VERSION,
            'exported_at' => gmdate(DATE_ATOM),
            'settings' => SettingValues::withoutSecrets(array_replace(Settings::defaults(), $settings)),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload) || strlen($payload) > self::MAX_BYTES) {
            $this->redirect('The settings could not be exported within the 1 MiB import limit.');
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="wps-cache-settings-' . gmdate('Y-m-d') . '.json"');
        echo $payload;
        exit;
    }

    public function import(): never
    {
        $this->authorizeChange('wpsc_import_settings');
        $upload = $_FILES['settings_file'] ?? [];
        $file = $upload['tmp_name'] ?? null;
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file) || !is_uploaded_file($file)) {
            $this->redirect('Upload a valid WPS Cache settings file.');
        }
        $content = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        $settings = is_string($content) ? $this->decode($content) : [];
        if (!$settings) {
            $this->redirect('Choose a WPS Cache JSON export up to 1 MiB with recognized settings.');
        }
        $current = get_option(Settings::OPTION, []);
        $current = array_replace(Settings::defaults(), is_array($current) ? $current : []);
        if (!SettingValues::canReuseCredentials($settings, $current)) {
            $this->redirect('This file changes a server with saved credentials. Review the Redis or S3 endpoint in settings before importing.');
        }
        $this->save($settings, 'Settings imported.');
    }

    /** @return array<string, mixed> */
    private function decode(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            return [];
        }
        $payload = json_decode($content, true, 6);
        if (($payload['format'] ?? null) !== 'wps-cache-settings' || !is_array($payload['settings'] ?? null)) {
            return [];
        }
        $defaults = Settings::defaults();
        $values = array_intersect_key($payload['settings'], $defaults);
        foreach ($values as $key => $value) {
            if (is_array($defaults[$key])) {
                if (!is_array($value) || !array_is_list($value)) {
                    return [];
                }
                foreach ($value as $item) {
                    if (!is_string($item)) {
                        return [];
                    }
                }
            } elseif (!is_scalar($value)) {
                return [];
            }
        }
        return $values;
    }

    public function preset(): never
    {
        $this->authorizeChange('wpsc_apply_preset');
        $name = $_POST['preset'] ?? null;
        if (!is_string($name) || !isset(self::PRESETS[$name])) {
            $this->redirect('Unknown preset.');
        }
        $this->save(self::PRESETS[$name] + ['settings_preset' => $name], ucfirst($name) . ' preset applied.');
    }

    public function recommendations(): never
    {
        $this->authorizeChange('wpsc_apply_recommendations');
        $notices = new NoticeManager();
        if (Recommendations::networkManaged()) {
            $notices->add('Network settings are active. No site settings changed.', 'warning');
        } else {
            // Recompute from saved preferences and live owners, never from posted keys or a masked profile.
            $stored = get_option(Settings::OPTION, []);
            $plan = new Recommendations(new Settings(is_array($stored) ? $stored : []), FeatureConflicts::owners());
            $changes = $plan->changes;
            if ($changes) {
                // The registered sanitizer merges this partial update and validates prerequisites.
                update_option(Settings::OPTION, $changes);
            }
            $saved = get_option(Settings::OPTION, []);
            $applied = array_filter($changes, static fn(bool $target, string $key): bool =>
                ($saved[$key] ?? null) === $target, ARRAY_FILTER_USE_BOTH);
            $failed = count($changes) - count($applied);
            $message = $applied ? Recommendations::summary($applied, true) : 'No settings changed.';
            if ($plan->skipped) {
                $message .= ' Skipped settings managed by ' . implode(', ', array_keys($plan->skipped)) . '.';
            }
            if ($failed) {
                $message .= sprintf(' Could not save %d of the requested changes.', $failed);
            }
            $notices->add($message, $failed ? 'warning' : 'success');
            foreach (get_settings_errors(Settings::OPTION) as $issue) {
                $notices->add($issue['message'], $issue['type']);
            }
        }
        wp_safe_redirect(admin_url('admin.php?page=wps-cache'));
        exit;
    }

    public function rollback(): never
    {
        $this->authorizeChange('wpsc_rollback_settings');
        if (!SettingsHistory::restoreLatest()) {
            $this->redirect('No valid settings snapshot could be restored.');
        }
        $this->redirect('Previous settings restored.', false);
    }

    private function authorizeChange(string $action): void
    {
        AdminRequest::authorize($action);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Use the settings form for this action.', 'Method not allowed', ['response' => 405]);
        }
    }

    private function save(array $changes, string $message): never
    {
        // The registered sanitizer merges changes into the stored site profile.
        if (!update_option(Settings::OPTION, $changes)) {
            $this->redirect('No settings changed.', get_settings_errors(Settings::OPTION) !== []);
        }
        $this->redirect($message, false);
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
