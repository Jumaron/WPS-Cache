<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Admin\Settings\Tabs;
use WPSCache\Admin\UI\Icon;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Admin\UI\TabManager;
use WPSCache\Admin\UI\Theme;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Server\ServerConfigGenerator;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Maintenance\DatabaseOptimizer;

final readonly class AdminPanelManager
{
    private const string ASSET_VERSION = WPSC_VERSION . '-ui3';

    public function __construct(
        private CacheManager $cacheManager,
        private DatabaseOptimizer $databaseOptimizer,
        private NoticeManager $noticeManager,
        private DropInManager $dropIns,
        private ObjectCacheCompatibility $objectCacheCompatibility,
    ) {
        add_action("admin_menu", [$this, "registerAdminMenu"]);
        add_action("admin_enqueue_scripts", [$this, "enqueueAssets"]);
    }

    public function registerAdminMenu(): void
    {
        add_menu_page(
            "WPS Cache",
            "WPS Cache",
            "manage_options",
            "wps-cache",
            [$this, "renderAdminPage"],
            "dashicons-performance",
            100,
        );
    }

    public static function registerAdminBarNode(\WP_Admin_Bar $wp_admin_bar): void
    {
        if (!current_user_can("manage_options")) {
            return;
        }

        $wp_admin_bar->add_node([
            "id" => "wpsc-toolbar",
            "title" => "WPS Cache",
            "href" => admin_url("admin.php?page=wps-cache"),
        ]);
        $purge_url = wp_nonce_url(
            admin_url("admin-post.php?action=wpsc_clear_cache"),
            "wpsc_clear_cache",
        );
        $wp_admin_bar->add_node([
            "parent" => "wpsc-toolbar",
            "id" => "wpsc-purge",
            "title" => "Purge All Caches",
            "href" => $purge_url,
            "meta" => [
                "class" => "wpsc-purge-trigger",
                "onclick" =>
                    "return confirm('" .
                    esc_js(__('Purge all configured cache layers? Pages will need to be rebuilt.', 'wps-cache')) .
                    "');",
            ],
        ]);
    }

    public static function enqueueStyles(bool $dashboard = false): void
    {
        $base = WPSC_PLUGIN_URL . 'assets/css/';
        $screen = $dashboard ? 'dashboard' : 'settings';
        add_action('admin_head', [Theme::class, 'initialize'], 0);
        wp_enqueue_style('wpsc-admin-css', $base . 'admin.css', [], self::ASSET_VERSION);
        wp_enqueue_style('wpsc-' . $screen, $base . $screen . '.css', ['wpsc-admin-css'], self::ASSET_VERSION);
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== "toplevel_page_wps-cache") {
            return;
        }

        $tab = (new TabManager())->getCurrentTab();
        self::enqueueStyles($tab === 'dashboard');
        // Let the browser fetch the controls while WordPress is still rendering the form.
        $deferred = ['strategy' => 'defer'];
        wp_enqueue_script('wpsc-admin-js', WPSC_PLUGIN_URL . 'assets/js/admin.js', [], self::ASSET_VERSION, $deferred);
        wp_localize_script('wpsc-admin-js', 'wpsc_admin', [
            'strings' => [
                'on' => __('On', 'wps-cache'),
                'off' => __('Off', 'wps-cache'),
                'notice_dismissed' => __('Notice dismissed.', 'wps-cache'),
                'saving' => __('Saving…', 'wps-cache'),
                'unsaved' => __('Unsaved changes', 'wps-cache'),
                'purge_confirm' => __('Purge all configured cache layers? Pages will need to be rebuilt.', 'wps-cache'),
                'purging' => __('Purging…', 'wps-cache'),
                'copied' => __('Copied!', 'wps-cache'),
                'show_password' => __('Show password', 'wps-cache'),
                'hide_password' => __('Hide password', 'wps-cache'),
            ],
        ]);
        if (in_array($tab, ['dashboard', 'database', 'monitoring', 'images'], true)) {
            wp_enqueue_script('wpsc-actions', WPSC_PLUGIN_URL . 'assets/js/' . $tab . '.js', ['wpsc-admin-js'], self::ASSET_VERSION, $deferred);
            $config = $tab === 'monitoring' ? [
                'rest_url' => rest_url('wps-cache/v1/lab'),
                'rest_nonce' => wp_create_nonce('wp_rest'),
            ] : [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('wpsc_ajax_nonce'),
            ];
            if ($tab === 'dashboard') {
                $config['preload_start'] = __('Finding pages…', 'wps-cache');
                $config['preload_loading'] = __('Preloading…', 'wps-cache');
                $config['preload_complete'] = __('Preloading complete. Refresh to see the latest counts.', 'wps-cache');
                $config['preload_done'] = __('Done', 'wps-cache');
            } elseif ($tab === 'images') {
                $config['image_complete'] = __('Image optimization complete.', 'wps-cache');
            }
            wp_localize_script('wpsc-actions', 'wpsc_actions', $config);
        }
    }

    public function renderAdminPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $tabs = new TabManager();
        $currentTab = $tabs->getCurrentTab();
        [$pageTitle, $description] = $tabs->heading($currentTab);
        $renderer = new SettingsRenderer($this->settings($currentTab));
        ?>
        <div class="wpsc-wrap">
            <div class="wpsc-mobile-bar">
                <button type="button" class="wpsc-menu-toggle" data-wpsc-sidebar-toggle aria-controls="wpsc-sidebar" aria-expanded="false" disabled>
                    <?php echo Icon::svg('cache'); ?> WPS Cache <?php echo Icon::svg('next'); ?>
                </button>
                <?php Theme::render(); ?>
            </div>
            <aside class="wpsc-sidebar" id="wpsc-sidebar" aria-label="WPS Cache navigation">
                <?php $tabs->renderSidebar($currentTab); ?>
            </aside>
            <div class="wpsc-scrim" data-wpsc-sidebar-close></div>
            <main class="wpsc-main">
                <?php if ($currentTab !== 'dashboard'): ?>
                    <header class="wpsc-header">
                        <div>
                            <h1><?php echo esc_html($pageTitle); ?></h1>
                            <p><?php echo esc_html($description); ?></p>
                        </div>
                        <select class="wpsc-jump" aria-label="Jump to section" hidden><option value="">Sections</option></select>
                        <?php $renderer->purgeButton(); ?>
                        <?php Theme::render(); ?>
                    </header>
                    <?php if (is_multisite() && get_site_option('wpsc_network_settings_enabled', false)): ?>
                        <div class="wpsc-notice warning" role="status">Network settings are active. Changes saved here apply when this site uses its own settings.</div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php settings_errors(Settings::OPTION); ?>
                <?php if (!empty($_GET['settings-updated'])): ?>
                    <?php settings_errors('general'); ?>
                <?php endif; ?>
                <?php $this->noticeManager->renderNotices(); ?>
                <?php $this->tab($currentTab)->render($renderer); ?>
            </main>
        </div>
        <?php
    }

    private function settings(string $tab): Settings
    {
        // Report the effective network configuration, but edit only this site's options.
        if ($tab === 'dashboard') {
            return (new SettingsRepository())->load();
        }
        $stored = get_option(Settings::OPTION, []);
        return new Settings(is_array($stored) ? $stored : []);
    }

    private function tab(string $tab): Tabs\SettingsTab
    {
        return match ($tab) {
            'cache' => new Tabs\CacheTab($this->dropIns),
            'delivery' => new Tabs\DeliveryTab(new ServerConfigGenerator()),
            'css_js' => new Tabs\OptimizationTab(),
            'experience' => new Tabs\ExperienceTab(),
            'media' => new Tabs\MediaTab(),
            'images' => new Tabs\ImagesTab(),
            'cdn' => new Tabs\CdnTab(),
            'database' => new Tabs\DatabaseTab($this->databaseOptimizer),
            'monitoring' => new Tabs\MonitoringTab(),
            'tweaks' => new Tabs\TweaksTab(),
            'tools' => new Tabs\ToolsTab(),
            default => new Tabs\DashboardTab($this->cacheManager, $this->dropIns, $this->objectCacheCompatibility),
        };
    }
}
