<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Admin\AdminRequest;
use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Config\Settings;

/** Owns settings registration and settings-page POST actions. */
final readonly class SettingsController
{
    public function __construct(private SettingsValidator $validator)
    {
    }

    public function boot(): void
    {
        add_action('admin_init', [$this, 'register']);
        add_action('update_option_' . Settings::OPTION, [SettingsHistory::class, 'record']);
        add_action('wpscac_settings_updated', static function (): void {
            delete_transient(MetricsCollector::CACHE_KEY);
        });
        add_action('admin_post_wpsc_refresh_stats', [$this, 'refreshStats']);
    }

    public function register(): void
    {
        // Activation persists the defaults. Registering the same array here makes
        // WordPress treat a change from those defaults as an add, skipping update hooks.
        register_setting(Settings::OPTION, Settings::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->validator, 'sanitizeSettings'],
        ]);
    }

    public function refreshStats(): never
    {
        AdminRequest::authorize('wpsc_refresh_stats');
        delete_transient(MetricsCollector::CACHE_KEY);
        AdminRequest::redirectBack();
    }
}
