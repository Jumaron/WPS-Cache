<?php

declare(strict_types=1);

namespace WPSCache\Config;

use WPSCache\Infrastructure\WordPress\DropInManager;

final readonly class SettingsRepository
{
    public const string VERSION_OPTION = 'wpsc_version';

    /** A single wp-config.php and pair of drop-ins serve the entire network. */
    public static function ownsSharedFiles(): bool
    {
        return !is_multisite() || is_main_site();
    }

    public static function canManageSharedFiles(): bool
    {
        return !is_multisite() || (is_main_site() && current_user_can('manage_network_options'));
    }

    public function load(): Settings
    {
        if (is_multisite() && get_site_option('wpsc_network_settings_enabled', false)) {
            $network = get_site_option('wpsc_network_settings', []);
            if (is_array($network)) {
                return new Settings(FeatureConflicts::effective($this->protectObjectCache($network)));
            }
        }
        $stored = get_option(Settings::OPTION, []);

        return new Settings(FeatureConflicts::effective(is_array($stored) ? $this->protectObjectCache($stored) : []));
    }

    /** Preserve dormant preferences on direct option writes, including network profiles. */
    public function preserveLocked(mixed $values, mixed $previous): mixed
    {
        if (!is_array($values)) {
            return $values;
        }
        foreach (FeatureConflicts::detect() as $key => $_) {
            if (is_array($previous) && array_key_exists($key, $previous)) {
                $values[$key] = $previous[$key];
            } else {
                unset($values[$key]);
            }
        }
        return $values;
    }

    /**
     * Ignore stale profiles and guard writes outside the admin settings form.
     * Ordinary page requests with both options off need no ownership checks.
     *
     * @template T
     * @param T $values
     * @return (T is array ? array : T)
     */
    public function protectObjectCache(mixed $values): mixed
    {
        if (is_array($values) && (!empty($values['redis_cache']) || !empty($values['memcached_cache']))) {
            $dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
            if ($dropIns->objectCacheConflict() !== null) {
                $values['redis_cache'] = false;
                $values['memcached_cache'] = false;
            }
        }
        return $values;
    }

    /** Notify subscribers only after WordPress has persisted the site option. */
    public function onUpdated(mixed $previous, mixed $current): void
    {
        if (is_array($current) && $previous !== $current) {
            if (is_multisite() && get_site_option('wpsc_network_settings_enabled', false)) {
                // Changes to a dormant site profile cannot affect the live network.
                return;
            }
            $settings = new Settings(FeatureConflicts::effective($current));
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
