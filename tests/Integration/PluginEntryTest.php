<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class PluginEntryTest extends TestCase
{
    public function testDefaultFrontendDefersInactiveServicesButCanScheduleMonitoring(): void
    {
        $result = $this->runSite(<<<'PHP'
            require $plugin . '/wps-cache.php';
            update_option('wpsc_version', WPSC_VERSION);
            do_action('plugins_loaded');
            $loaded = [
                class_exists(WPSCache\Admin\AdminPanelManager::class, false),
                class_exists(WPSCache\Monitoring\PerformanceMonitor::class, false),
                class_exists(WPSCache\Integration\Cloudflare\CloudflarePurger::class, false),
                class_exists(WPSCache\Optimization\Media\ImageProcessor::class, false),
                isset(WPTestState::$hooks['rest_api_init']),
            ];
            $schedule = WPTestState::$hooks['wpscac_settings_updated'][30][0][0];
            $schedule(['uptime_monitor' => true, 'uptime_interval' => 'daily']);
            $loaded[] = wp_get_schedule('wpsc_uptime_check');
            echo json_encode($loaded);
            PHP);
        $this->assertSame([false, false, false, false, true, 'daily'], $result);
    }

    public function testRealEntryRegistersAdminAndUpgradesOldOwnedFilesOnce(): void
    {
        $result = $this->runSite(<<<'PHP'
            WPTestState::$admin = true;
            update_option('wpsc_version', '0.3.1');
            update_option('wpsc_settings', ['html_cache' => true, 'cache_lifetime' => 970]);
            file_put_contents(ABSPATH . 'wp-config.php', "<?php\ndefine('WP_CACHE', true);\n");
            file_put_contents(WP_CONTENT_DIR . '/advanced-cache.php', '<?php // WPS Cache legacy');
            require $plugin . '/wps-cache.php';
            do_action('plugins_loaded');
            $runtime = require WPSC_CACHE_DIR . 'runtime.php';
            $before = count($GLOBALS['wpdb']->queries);
            do_action('plugins_loaded');
            echo json_encode([
                'version' => get_option('wpsc_version'),
                'admin' => isset(WPTestState::$hooks['admin_menu'], WPTestState::$hooks['admin_init']),
                'refreshed' => file_get_contents(WP_CONTENT_DIR . '/advanced-cache.php') === file_get_contents($plugin . '/includes/advanced-cache-template.php'),
                'ttl' => $runtime['ttl'],
                'once' => $before === count($GLOBALS['wpdb']->queries),
            ]);
            PHP);
        $this->assertSame([
            'version' => WPSC_VERSION, 'admin' => true, 'refreshed' => true, 'ttl' => 970, 'once' => true,
        ], $result);
    }

    public function testUninstallKeepsForeignDropInsAndTheirConfiguration(): void
    {
        $result = $this->runSite(<<<'PHP'
            define('WP_UNINSTALL_PLUGIN', true);
            file_put_contents(ABSPATH . 'wp-config.php', "<?php\ndefine('WP_CACHE', true);\n");
            file_put_contents(WP_CONTENT_DIR . '/advanced-cache.php', '<?php // Other plugin with WPS-Cache compatibility');
            file_put_contents(WP_CONTENT_DIR . '/object-cache.php', '<?php // WPS-Cache Redis Object Cache Backend');
            mkdir(WP_CONTENT_DIR . '/cache/wps-cache/html', 0755, true);
            update_option('wpsc_settings', ['html_cache' => true]);
            update_option('unrelated', true);
            wp_schedule_single_event(123, 'wpsc_preload_batch');
            require $plugin . '/uninstall.php';
            echo json_encode([
                is_file(WP_CONTENT_DIR . '/advanced-cache.php'),
                str_contains(file_get_contents(ABSPATH . 'wp-config.php'), 'WP_CACHE'),
                is_file(WP_CONTENT_DIR . '/object-cache.php'),
                is_dir(WP_CONTENT_DIR . '/cache/wps-cache'),
                get_option('wpsc_settings'),
                get_option('unrelated'),
                wp_next_scheduled('wpsc_preload_batch'),
            ]);
            PHP);
        $this->assertSame([true, true, false, false, false, true, false], $result);
    }

    public function testAjaxBootstrapSkipsTheSettingsUiAndOnlyLoadsRequestedActions(): void
    {
        foreach (['heartbeat', 'wpsc_image_batch', 'wpsc_manual_db_cleanup', 'wpsc_get_preload_urls'] as $action) {
            $result = $this->runSite('$_REQUEST["action"] = ' . var_export($action, true) . ";\n" . <<<'PHP'
                define('DOING_AJAX', true);
                WPTestState::$admin = true;
                require $plugin . '/wps-cache.php';
                echo json_encode([
                    isset(WPTestState::$hooks['wp_ajax_' . $_REQUEST['action']]),
                    isset(WPTestState::$hooks['admin_menu']),
                    class_exists(WPSCache\Admin\Settings\SettingsValidator::class, false),
                ]);
                PHP);
            $this->assertSame([$action !== 'heartbeat', false, false], $result);
        }
    }

    private function runSite(string $body): array
    {
        $site = $this->temporaryDirectory('wp-entry');
        mkdir($site . '/wp-content');
        $script = <<<'PHP'
            <?php
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            define('MINUTE_IN_SECONDS', 60);
            define('DAY_IN_SECONDS', 86400);
            define('WEEK_IN_SECONDS', 604800);
            $plugin = $argv[1];
            require $argv[2];
            PHP;
        file_put_contents($site . '/index.php', $script . "\n" . $body);
        $output = $this->runPhp([PHP_BINARY, $site . '/index.php', WPSC_PLUGIN_DIR, dirname(__DIR__) . '/Framework/WordPress.php']);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }
}
