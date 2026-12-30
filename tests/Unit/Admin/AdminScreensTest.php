<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Admin;

use WPSCache\Admin\AdminPanelManager;
use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Admin\NetworkController;
use WPSCache\Admin\Settings\Recommendations;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Admin\UI\TabManager;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Tests\Framework\TestCase;

final class AdminScreensTest extends TestCase
{
    public function testMalformedAndUnknownTabNamesFallBackToDashboard(): void
    {
        $tabs = new TabManager();
        foreach ([['cache'], 'missing', 'cache!'] as $name) {
            $_GET['tab'] = $name;
            $this->assertSame('dashboard', $tabs->getCurrentTab());
        }
    }

    private function panel(): AdminPanelManager
    {
        require_once __DIR__ . '/view-functions.php';
        \WPTestState::$admin = true;
        $dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
        return new AdminPanelManager(
            new CacheManager(),
            new DatabaseOptimizer(Settings::defaults()),
            new NoticeManager(),
            $dropIns,
            new ObjectCacheCompatibility($dropIns, WPSC_CACHE_DIR . 'object-runtime.php'),
        );
    }

    private function renderScreen(AdminPanelManager $panel, string $tab): string
    {
        $_GET['tab'] = $tab;
        ob_start();
        try {
            $panel->renderAdminPage();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testDisabledMetricsDoNotDisablePreloading(): void
    {
        \WPTestState::$options[Settings::OPTION] = [
            'html_cache' => true,
            'enable_metrics' => false,
            'preload_concurrency' => 6,
        ];
        $html = $this->renderScreen($this->panel(), 'dashboard');
        $this->assertContains('Page cache Enabled', strip_tags($html));
        $this->assertContains('tab=monitoring#wpsc_enable_metrics', $html);
        $this->assertContains('data-concurrency="6"', $html);
        $this->assertFalse(str_contains($html, 'Cached pages'));
        $this->assertFalse(str_contains($html, 'No requests yet'));
    }

    public function testOnlyTheCurrentScreenLoadsItsAdminAssets(): void
    {
        $panel = $this->panel();
        $loaded = [];
        add_action('test_admin_asset', function (string $url) use (&$loaded): void {
            $path = substr($url, strlen(WPSC_PLUGIN_URL));
            $this->assertFileExists(WPSC_PLUGIN_DIR . $path);
            $loaded[] = basename($path);
        });
        $panel->enqueueAssets('index.php');
        $this->assertSame([], $loaded);
        foreach (['dashboard', 'monitoring', 'images', 'database', 'cache', 'tools'] as $tab) {
            $_GET['tab'] = $tab;
            $loaded = [];
            $panel->enqueueAssets('toplevel_page_wps-cache');
            $expected = ['admin.css', $tab === 'dashboard' ? 'dashboard.css' : 'settings.css', 'admin.js'];
            if (!in_array($tab, ['cache', 'tools'], true)) {
                $expected[] = $tab . '.js';
            }
            $this->assertSame($expected, $loaded);
        }
    }

    public function testActionFeedbackIsVisibleOnlyToTheAdministratorWhoStartedIt(): void
    {
        require_once __DIR__ . '/view-functions.php';
        $notices = new NoticeManager();
        $GLOBALS['wpsc_test_admin_id'] = 1;
        $notices->add('Cache cleared for this administrator.');
        foreach ([2, 1, 1] as $i => $user) {
            $GLOBALS['wpsc_test_admin_id'] = $user;
            ob_start();
            $notices->renderNotices();
            $result = ob_get_clean();
            $this->assertSame($i === 1, str_contains($result, 'Cache cleared for this administrator.'));
        }
        unset($GLOBALS['wpsc_test_admin_id']);
    }

    public function testNetworkControlsKeepTheirPostTargetAndRequirePermission(): void
    {
        require_once __DIR__ . '/view-functions.php';
        $network = new NetworkController();
        foreach ([false, true] as $allowed) {
            \WPTestState::$admin = $allowed;
            ob_start();
            try {
                $network->render();
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (!$allowed) {
                $this->assertSame('', $html);
                continue;
            }
            $this->assertContains('network/edit.php?action=wpsc_network_settings', $html);
            $this->assertContains('nonce-wpsc_network_settings', $html);
            $this->assertContains('name="enabled"', $html);
            $this->assertContains('name="copy_current"', $html);
        }
    }

    public function testDisabledPageCacheOffersSetupInsteadOfPreloading(): void
    {
        \WPTestState::$options[Settings::OPTION] = ['html_cache' => false, 'enable_metrics' => true];
        $html = $this->renderScreen($this->panel(), 'dashboard');
        $this->assertContains('Page cache Disabled', strip_tags($html));
        $this->assertContains('Set up page cache', $html);
        $this->assertFalse(str_contains($html, 'id="wpsc-start-preload"'));
        $this->assertFalse(str_contains($html, 'No requests yet'));
    }

    public function testAdviceDescribesSwitchesIndependentlyOfSavedChoices(): void
    {
        update_option(Settings::OPTION, ['css_combine' => true, 'css_minify' => false]);
        $assets = $this->renderScreen($this->panel(), 'css_js');
        foreach (['css_combine' => 'off', 'js_combine' => 'off', 'css_minify' => 'on', 'js_minify' => 'on'] as $key => $advice) {
            $this->assertContains('wpsc-advice--' . $advice . '" id="wpsc_' . $key . '_advice"', $assets);
            $this->assertContains('aria-describedby="wpsc_' . $key . '_advice wpsc_' . $key . '_desc"', $assets);
        }
        $this->assertSame(2, substr_count($assets, 'Not recommended'));
        $this->assertSame(2, substr_count($assets, 'Recommended'));
        $this->assertContains('aria-describedby="wpsc_css_async_desc"', $assets);
        $this->assertTrue((bool) preg_match('/id="wpsc_css_combine"[^>]+aria-checked="true"/', $assets));
        $this->assertTrue((bool) preg_match('/id="wpsc_css_minify"[^>]+aria-checked="false"/', $assets));
    }

    public function testLocksAreGroupedByProviderAndKeepIndependentControlsVisible(): void
    {
        update_option('active_plugins', ['litespeed-cache/litespeed-cache.php']);
        foreach (['optm-css_min', 'optm-css_comb', 'misc-heartbeat_back'] as $key) {
            update_option('litespeed.conf.' . $key, '1');
        }
        update_option(Settings::OPTION, ['heartbeat_disable_admin' => true, 'css_minify' => true]);
        $panel = $this->panel();
        $assets = $this->renderScreen($panel, 'css_js');
        $this->assertSame(1, substr_count($assets, 'class="wpsc-feature-lock"'));
        $this->assertContains('CSS minification and CSS combination', $assets);
        $this->assertContains('id="wpsc_css_async"', $assets);
        $this->assertFalse(str_contains($assets, 'id="wpsc_css_minify"'));
        $this->assertFalse(str_contains($assets, 'wpsc_css_minify_advice'));
        $this->assertFalse(str_contains($assets, 'wpsc_css_combine_advice'));
        $this->assertContains('wpsc_js_combine_advice', $assets);
        $tweaks = $this->renderScreen($panel, 'tweaks');
        $this->assertContains('id="wpsc_heartbeat_disable_editor"', $tweaks);
        $this->assertFalse(str_contains($tweaks, 'id="wpsc_heartbeat_disable_admin"'));
        $dashboard = $this->renderScreen($panel, 'dashboard');
        $this->assertContains('<small>LiteSpeed Cache</small>', $dashboard);
        $this->assertContains('class="wpsc-lock-badge"', $dashboard);
        update_option('active_plugins', []);
        $this->assertContains('id="wpsc_heartbeat_disable_admin"', $this->renderScreen($panel, 'tweaks'));
        $this->assertTrue(get_option(Settings::OPTION)['heartbeat_disable_admin']);
    }

    public function testObjectCacheSwitchesReferenceEachOther(): void
    {
        \WPTestState::$externalObjectCache = false;
        $html = $this->renderScreen($this->panel(), 'cache');
        foreach (['redis' => 'memcached', 'memcached' => 'redis'] as $backend => $other) {
            preg_match('/<input\b[^>]*\bid="wpsc_' . $backend . '_cache"[^>]*>/', $html, $input);
            $this->assertContains('data-exclusive="wpsc_' . $other . '_cache"', $input[0] ?? '');
        }
    }

    public function testActiveRedisPluginReplacesAllObjectCacheInputsAndActionsWithALock(): void
    {
        \WPTestState::$externalObjectCache = false;
        update_option('active_plugins', ['redis-cache/redis-cache.php']);
        update_option(Settings::OPTION, ['redis_cache' => true, 'redis_host' => 'previous.internal']);
        $panel = $this->panel();
        foreach (['dashboard', 'cache'] as $tab) {
            $html = $this->renderScreen($panel, $tab);
            $this->assertContains('wpsc-object-lock', $html);
            $this->assertContains('Redis Object Cache plugin is active', $html);
            $this->assertContains('options-general.php?page=redis-cache', $html);
            foreach (['wpsc_settings[redis_', 'wpsc_settings[memcached_', 'wpsc_install_object_cache',
                'wpsc_remove_object_cache', 'previous.internal'] as $field) {
                $this->assertFalse(str_contains($html, $field));
            }
        }
        $this->assertContains('wpsc_settings[cache_lifetime]', $html);
    }

    private function renderSnapshot(int $files, int $hits, int $misses): string
    {
        set_transient(MetricsCollector::CACHE_KEY, [
            'timestamp' => '2026-12-29 17:26:49',
            'html' => [
                'enabled' => true,
                'files' => $files,
                'size' => '12 MB',
                'traffic' => ['hits' => $hits, 'misses' => $misses, 'bytes_served' => 867],
            ],
            'redis' => ['enabled' => false],
            'system' => ['php_version' => PHP_VERSION, 'server' => 'Apache'],
        ]);
        return $this->renderScreen($this->panel(), 'dashboard');
    }

    public function testDashboardPreviewsEditableRecommendationsAndSkipsLockedPreferences(): void
    {
        $settings = array_map(static fn(array $target): bool => $target[0], Recommendations::TARGETS);
        $settings['css_combine'] = true;
        $settings['html_cache'] = false;
        update_option(Settings::OPTION, $settings);
        update_option('active_plugins', ['wp-super-cache/wp-cache.php']);
        $html = $this->renderSnapshot(0, 0, 0);
        $this->assertContains('Turn off 1 setting.', $html);
        $this->assertContains('Skipped · WP Super Cache', $html);
        $this->assertContains('1 locked', $html);
        $this->assertContains('value="wpsc_apply_recommendations"', $html);
        $this->assertContains('value="nonce-wpsc_apply_recommendations"', $html);
        $settings['css_combine'] = false;
        update_option(Settings::OPTION, $settings);
        $html = $this->renderSnapshot(0, 0, 0);
        $this->assertContains('View skipped settings', $html);
        $this->assertFalse(str_contains($html, 'wpsc_apply_recommendations'));
        update_option('active_plugins', []);
        $this->assertContains('Turn on 1 setting.', $this->renderSnapshot(0, 0, 0));
    }

    public function testHitRateDistinguishesNoTrafficFromAllMisses(): void
    {
        $empty = $this->renderSnapshot(0, 0, 0);
        $this->assertContains('No requests yet', $empty);
        $this->assertFalse(str_contains($empty, '<strong>0%</strong>'));
        $misses = $this->renderSnapshot(1, 0, 1);
        $this->assertContains('<strong>0%</strong>', $misses);
        $this->assertFalse(str_contains($misses, 'No requests yet'));
    }

    public function testDashboardShowsSnapshotCountsAndMatchingHitRate(): void
    {
        $html = $this->renderSnapshot(1234, 1400, 200);
        $this->assertContains('Updated 17:26', $html);
        $this->assertContains('stroke-dasharray="87.5 100"', $html);
        $this->assertContains('87.5%', $html);
        $this->assertContains('Cached pages</dt><dd>1,234', $html);
        $this->assertContains('Cache size</dt><dd>12 MB', $html);
        $this->assertContains('Data served</dt><dd>867 B', $html);
        $this->assertContains('Cache hits</dt><dd>1,400', $html);
        $this->assertContains('Cache misses</dt><dd>200', $html);
        $this->assertContains('Total requests</dt><dd>1,600', $html);
    }

    public function testInterruptedFileCountHidesPartialTotalsButKeepsTraffic(): void
    {
        $html = $this->renderSnapshot(-1, 3, 1);
        $this->assertContains('Refresh to recount', $html);
        $this->assertContains('value="wpsc_refresh_stats"', $html);
        $this->assertFalse(str_contains($html, '<dd>-1</dd>'));
        $this->assertFalse(str_contains($html, '12 MB'));
        $this->assertContains('75%', $html);
    }

    public function testEveryScreenRendersItsOwnControlsAndKeepsSecretsOutOfMarkup(): void
    {
        \WPTestState::$externalObjectCache = false;
        \WPTestState::$options[Settings::OPTION] = [
            'redis_password' => 'example-secret',
            'cf_api_token' => 'example-secret',
            'media_offload_secret_key' => 'example-secret',
            'pagespeed_api_key' => 'example-secret',
            'enable_metrics' => false,
        ];

        $panel = $this->panel();

        $screens = [
            'dashboard' => 'wpsc-start-preload',
            'cache' => 'wpsc_settings[redis_host]',
            'delivery' => 'wpsc_settings[cache_query_mode]',
            'css_js' => 'wpsc_settings[js_delay]',
            'experience' => 'wpsc_settings[font_localize_google]',
            'media' => 'wpsc_settings[media_lazy_load]',
            'images' => 'wpsc_settings[media_offload_secret_key]',
            'cdn' => 'wpsc_settings[cf_api_token]',
            'database' => 'wpsc_settings[db_clean_revisions]',
            'monitoring' => 'wpsc_settings[pagespeed_api_key]',
            'tweaks' => 'wpsc_settings[heartbeat_frequency]',
            'tools' => 'wpsc_settings[optimization_safe_mode]',
        ];

        $owners = [];
        $original = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function tables(string $scope): array { return ['wp_posts']; }
            public function __get(string $table): string { return $this->prefix . $table; }
            public function get_row(string $sql): object { return new \stdClass(); }
            public function get_var(string $sql): int { return 0; }
            public function get_results(string $sql): array { return []; }
            public function esc_like(string $value): string { return $value; }
            public function prepare(string $sql, mixed ...$args): string { return $sql; }
        };
        try {
            foreach ($screens as $key => $control) {
                $html = $this->renderScreen($panel, $key);
                $this->assertContains($control, $html);
                $this->assertSame(1, substr_count($html, 'aria-current="page"'));
                $this->assertSame(count($screens), substr_count($html, 'class="wpsc-nav-item'));
                $this->assertSame(substr_count($html, '<form '), substr_count($html, '</form>'));
                $this->assertFalse(str_contains($html, 'example-secret'));
                $this->assertFalse(str_contains($html, '<script>'));
                preg_match_all('/name="wpsc_settings\[([^\]]+)\]"/', $html, $fields);
                $this->assertSame([], array_diff($fields[1], array_keys(Settings::defaults())));
                // Radio choices and the hidden off value of a switch share one name.
                foreach (array_unique($fields[1]) as $field) {
                    $this->assertFalse(isset($owners[$field]), "Setting {$field} appears on multiple screens.");
                    $owners[$field] = $key;
                }
            }
        } finally {
            $GLOBALS['wpdb'] = $original;
        }

        $nonFormOptions = ['woo_support', 'settings_preset', 'multisite_mode'];
        $this->assertSame([], array_diff(array_keys(Settings::defaults()), array_keys($owners), $nonFormOptions));
        $moved = [
            'cache' => ['preload_interval', 'preload_source', 'preload_batch_size', 'preload_concurrency'],
            'delivery' => ['nginx_cache', 'varnish_cache'],
            'css_js' => [
                'css_combine', 'excluded_css_minify', 'css_async', 'css_rendered_profiles', 'css_critical_rendered',
                'css_linked_prune', 'css_profile_retention', 'js_combine', 'excluded_js_minify', 'js_defer_inline',
                'js_delay_strategy', 'js_delay_timeout', 'self_host_asset_urls', 'asset_unload_rules',
            ],
            'experience' => ['font_localize_google', 'font_display_swap', 'speculative_loading'],
            'media' => [
                'media_lcp_preload', 'media_lazy_backgrounds', 'media_responsive_images', 'media_lqip',
                'media_lazy_load_video', 'media_vimeo_facade', 'media_maps_facade',
            ],
        ];
        foreach ($moved as $tab => $settings) {
            foreach ($settings as $setting) {
                $this->assertSame($tab, $owners[$setting] ?? null, "Expected {$setting} on {$tab}.");
            }
        }
    }
}
