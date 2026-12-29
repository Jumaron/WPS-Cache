<?php

declare(strict_types=1);

namespace WPSCache\Config;

final readonly class SettingsRepository
{
    public function load(): Settings
    {
        if (is_multisite() && get_site_option('wpsc_network_settings_enabled', false)) {
            $network = get_site_option('wpsc_network_settings', []);
            if (is_array($network)) {
                return new Settings($network);
            }
        }
        $stored = get_option(Settings::OPTION, []);

        return new Settings(is_array($stored) ? $stored : []);
    }

    /** Notify subscribers only after WordPress has persisted the site option. */
    public function onUpdated(mixed $previous, mixed $current): void
    {
        if (is_array($current) && $previous !== $current) {
            $settings = is_multisite() ? $this->load() : new Settings($current);
            do_action('wpscac_settings_updated', $settings->all());
        }
    }

    public function installDefaults(): void
    {
        if (get_option(Settings::OPTION, false) === false) {
            update_option(Settings::OPTION, Settings::defaults());
        }
    }
}
