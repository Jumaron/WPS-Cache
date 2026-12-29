<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Admin;

use WPSCache\Admin\AdminPanelManager;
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

    public function testEveryScreenRendersItsOwnControlsAndKeepsSecretsOutOfMarkup(): void
    {
        require_once __DIR__ . '/view-functions.php';
        \WPTestState::$admin = true;
        \WPTestState::$options[Settings::OPTION] = [
            'redis_password' => 'example-secret',
            'cf_api_token' => 'example-secret',
            'media_offload_secret_key' => 'example-secret',
            'pagespeed_api_key' => 'example-secret',
            'enable_metrics' => false,
        ];

        $dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
        $panel = new AdminPanelManager(
            new CacheManager(),
            new DatabaseOptimizer(Settings::defaults()),
            new NoticeManager(),
            $dropIns,
            new ObjectCacheCompatibility($dropIns, WPSC_CACHE_DIR . 'object-runtime.php'),
        );

        $screens = [
            'dashboard' => 'wpsc-start-preload',
            'cache' => 'wpsc_settings[redis_host]',
            'delivery' => 'wpsc_settings[cache_query_mode]',
            'css_js' => 'wpsc_settings[js_delay]',
            'experience' => 'wpsc_settings[css_critical_rendered]',
            'media' => 'wpsc_settings[media_lazy_load]',
            'images' => 'wpsc_settings[media_offload_secret_key]',
            'cdn' => 'wpsc_settings[cf_api_token]',
            'database' => 'wpsc_settings[db_clean_revisions]',
            'monitoring' => 'wpsc_settings[pagespeed_api_key]',
            'tweaks' => 'wpsc_settings[heartbeat_frequency]',
            'tools' => 'wpsc_settings[optimization_safe_mode]',
        ];

        $original = $GLOBALS['wpdb'];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function __get(string $table): string { return $this->prefix . $table; }
            public function get_row(string $sql): object { return new \stdClass(); }
            public function get_var(string $sql): int { return 0; }
            public function get_results(string $sql): array { return []; }
            public function esc_like(string $value): string { return $value; }
            public function prepare(string $sql, mixed ...$args): string { return $sql; }
        };
        try {
            foreach ($screens as $key => $control) {
                $_GET['tab'] = $key;
                ob_start();
                try {
                    $panel->renderAdminPage();
                    $html = (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                $this->assertContains($control, $html);
                $this->assertSame(1, substr_count($html, 'aria-current="page"'));
                $this->assertSame(count($screens), substr_count($html, 'class="wpsc-nav-item'));
                $this->assertSame(substr_count($html, '<form '), substr_count($html, '</form>'));
                $this->assertFalse(str_contains($html, 'example-secret'));
                $this->assertFalse(str_contains($html, '<script>'));
                preg_match_all('/name="wpsc_settings\[([^\]]+)\]"/', $html, $fields);
                $this->assertSame([], array_diff($fields[1], array_keys(Settings::defaults())));
            }
        } finally {
            $GLOBALS['wpdb'] = $original;
        }
    }
}
