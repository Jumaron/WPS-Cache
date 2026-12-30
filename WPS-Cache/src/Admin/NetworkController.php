<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use WPSCache\Admin\UI\Icon;
use WPSCache\Admin\UI\Theme;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;

final class NetworkController
{
    public function boot(): void
    {
        if (!is_multisite()) {
            return;
        }
        add_action('network_admin_menu', [$this, 'menu']);
        add_action('network_admin_edit_wpsc_network_settings', [$this, 'save']);
    }

    public function menu(): void
    {
        $page = add_submenu_page('settings.php', 'WPS Cache Network', 'WPS Cache', 'manage_network_options', 'wps-cache-network', [$this, 'render']);
        if ($page) {
            add_action('load-' . $page, static function (): void {
                AdminPanelManager::enqueueStyles();
            });
        }
    }

    public function render(): void
    {
        if (!current_user_can('manage_network_options')) {
            return;
        }
        $enabled = (bool) get_site_option('wpsc_network_settings_enabled', false);
        ?>
        <div class="wpsc-wrap wpsc-network">
            <main class="wpsc-main">
                <div class="wpsc-brand"><?php echo Icon::svg('cache'); ?> WPS Cache <?php Theme::render(); ?></div>
                <header class="wpsc-header">
                    <div>
                        <h1>Network settings</h1>
                        <p>Share one configuration across the network. Each site keeps its own cached pages and URLs.</p>
                    </div>
                </header>
                <?php if (($_GET['updated'] ?? '') === '1'): ?>
                    <div class="wpsc-notice success" role="status">Network settings saved.</div>
                <?php endif; ?>
                <form method="post" class="wpsc-section" action="<?php echo esc_url(network_admin_url('edit.php?action=wpsc_network_settings')); ?>">
                    <?php wp_nonce_field('wpsc_network_settings'); ?>
                    <div class="wpsc-section-body">
                        <label class="wpsc-setting-row">
                            <span>
                                <span class="wpsc-setting-label">Use network settings</span>
                                <span class="wpsc-setting-sub">Apply the network profile to every site. Turn this off to use each site’s saved settings.</span>
                            </span>
                            <span class="wpsc-switch"><input type="checkbox" role="switch" name="enabled" value="1" <?php checked($enabled); ?>><span class="wpsc-slider"></span></span>
                        </label>
                        <label class="wpsc-setting-row">
                            <span>
                                <span class="wpsc-setting-label">Copy the current site’s settings</span>
                                <span class="wpsc-setting-sub">Replace the network profile with this site’s complete configuration, including credentials, when you save.</span>
                            </span>
                            <span class="wpsc-switch"><input type="checkbox" name="copy_current" value="1"><span class="wpsc-slider"></span></span>
                        </label>
                    </div>
                    <div class="wpsc-inline-tool">
                        <button class="wpsc-btn-primary" type="submit"><?php echo Icon::svg('check'); ?> Save network settings</button>
                    </div>
                </form>
            </main>
        </div>
        <?php
    }

    public function save(): never
    {
        AdminRequest::authorize('wpsc_network_settings', 'manage_network_options');
        update_site_option('wpsc_network_settings_enabled', !empty($_POST['enabled']));
        if (!empty($_POST['copy_current'])) {
            $current = get_option(Settings::OPTION, []);
            $profile = new Settings(is_array($current) ? $current : []);
            update_site_option('wpsc_network_settings', $profile->all());
        }
        do_action('wpscac_settings_updated', (new SettingsRepository())->load()->all());
        wp_safe_redirect(network_admin_url('settings.php?page=wps-cache-network&updated=1'));
        exit;
    }
}
