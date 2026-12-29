<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Admin\Settings\Tabs;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Admin\UI\TabManager;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Server\ServerConfigGenerator;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Maintenance\DatabaseOptimizer;

final readonly class AdminPanelManager
{
    public function __construct(
        private CacheManager $cacheManager,
        private DatabaseOptimizer $databaseOptimizer,
        private NoticeManager $noticeManager,
        private DropInManager $dropIns,
        private ObjectCacheCompatibility $objectCacheCompatibility,
    ) {
        add_action("admin_menu", [$this, "registerAdminMenu"]);
        add_action("admin_bar_menu", [$this, "registerAdminBarNode"], 99);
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

    public function registerAdminBarNode(\WP_Admin_Bar $wp_admin_bar): void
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
                    esc_js(__("Are you sure?", "wps-cache")) .
                    "');",
            ],
        ]);
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== "toplevel_page_wps-cache") {
            return;
        }

        wp_enqueue_style(
            "wpsc-admin-css",
            WPSC_PLUGIN_URL . "assets/css/admin.css",
            [],
            WPSC_VERSION,
        );
        wp_enqueue_script(
            "wpsc-admin-js",
            WPSC_PLUGIN_URL . "assets/js/admin.js",
            [],
            WPSC_VERSION,
            ['strategy' => 'defer', 'in_footer' => true],
        );

        wp_localize_script("wpsc-admin-js", "wpsc_admin", [
            "ajax_url" => admin_url("admin-ajax.php"),
            "nonce" => wp_create_nonce("wpsc_ajax_nonce"),
            "rest_url" => rest_url('wps-cache/v1/lab'),
            "rest_nonce" => wp_create_nonce('wp_rest'),
            "preload_concurrency" => max(1, min(10, (new SettingsRepository())->load()->integer('preload_concurrency'))),
            "strings" => [
                "on" => __("On", "wps-cache"),
                "off" => __("Off", "wps-cache"),
                "notice_dismissed" => __("Notice dismissed.", "wps-cache"),
                "saving" => __("Saving...", "wps-cache"),
                "purge_confirm" => __("Are you sure?", "wps-cache"),
                "purging" => __("Purging...", "wps-cache"),
                "copied" => __("Copied!", "wps-cache"),
                "preload_start" => __("Gathering URLs...", "wps-cache"),
                "preload_loading" => __("Preloading...", "wps-cache"),
                "preload_done" => __("Done!", "wps-cache"),
                "preload_complete" => __("Preloading Complete!", "wps-cache"),
                "show_password" => __("Show password", "wps-cache"),
                "hide_password" => __("Hide password", "wps-cache"),
                "image_complete" => __("Image optimization complete.", "wps-cache"),
            ],
        ]);
    }

    public function renderAdminPage(): void
    {
        if (!current_user_can("manage_options")) {
            return;
        }
        $tabs = new TabManager();
        $currentTab = $tabs->getCurrentTab();
        [$pageTitle, $pageDescription] = $tabs->heading($currentTab);
        ?>
        <div class="wpsc-wrap">
            <noscript><style>.wpsc-conditional[hidden]{display:block}</style></noscript>
            <div class="wpsc-app-container">
                <aside class="wpsc-sidebar" id="wpsc-sidebar" aria-label="WPS Cache navigation">
                    <div class="wpsc-brand">
                        <span class="wpsc-brand-mark" aria-hidden="true"><span class="dashicons dashicons-performance"></span></span>
                        <span class="wpsc-brand-copy">
                            <strong>WPS Cache</strong>
                            <small>Performance suite</small>
                        </span>
                    </div>
                    <?php $tabs->renderSidebar($currentTab); ?>
                    <div class="wpsc-sidebar-footer">
                        <span class="wpsc-version-dot" aria-hidden="true"></span>
                        <span>WPS Cache <?php echo esc_html(WPSC_VERSION); ?></span>
                    </div>
                </aside>
                <button type="button" class="wpsc-sidebar-scrim" data-wpsc-sidebar-close aria-label="Close navigation" tabindex="-1"></button>
                <main class="wpsc-content-area">
                    <header class="wpsc-header-bar">
                        <div class="wpsc-header-leading">
                            <button type="button" class="wpsc-icon-btn wpsc-menu-toggle" data-wpsc-sidebar-toggle aria-controls="wpsc-sidebar" aria-expanded="false" aria-label="Open navigation">
                                <span class="dashicons dashicons-menu-alt3" aria-hidden="true"></span>
                            </button>
                            <div>
                                <span class="wpsc-page-eyebrow">Performance workspace</span>
                                <h2 class="wpsc-page-title"><?php echo esc_html($pageTitle); ?></h2>
                                <p class="wpsc-page-description"><?php echo esc_html($pageDescription); ?></p>
                            </div>
                        </div>
                        <div class="wpsc-actions">
                            <span class="wpsc-header-status"><span aria-hidden="true"></span>System ready</span>
                            <a href="<?php echo esc_url(
                                wp_nonce_url(
                                    admin_url(
                                        "admin-post.php?action=wpsc_clear_cache",
                                    ),
                                    "wpsc_clear_cache",
                                ),
                            ); ?>"
                               class="wpsc-btn-ghost-danger wpsc-confirm-trigger" data-loading-text="Purging…">
                               <span class="dashicons dashicons-trash" aria-hidden="true"></span> Purge cache
                            </a>
                        </div>
                    </header>
                    <?php settings_errors(Settings::OPTION); ?>
                    <?php $this->noticeManager->renderNotices(); ?>
                    <div class="wpsc-scroll-canvas">
                        <?php $this->tab($currentTab)->render(new SettingsRenderer($this->settings($currentTab))); ?>
                    </div>
                </main>
            </div>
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
            'cache' => new Tabs\CacheTab(),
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
