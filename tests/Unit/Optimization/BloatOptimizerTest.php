<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Optimization;

use WPSCache\Optimization\WordPress\BloatOptimizer;
use WPSCache\Config\Settings;
use WPSCache\Tests\Framework\TestCase;

final class BloatOptimizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/tweaks-functions.php';
    }

    public function testCleanInstallLeavesCoreFeaturesAndCustomHeartbeatIntact(): void
    {
        $optimizer = new BloatOptimizer(Settings::defaults());
        $this->assertSame('wordpress-tweaks', $optimizer->id());
        $optimizer->boot();
        do_action('init');
        do_action('wp_enqueue_scripts');
        $this->assertSame([], \WPTestState::$evicted);
        $this->assertSame(['interval' => 25], apply_filters('heartbeat_settings', ['interval' => 25]));
        foreach (['style_loader_src', 'script_loader_src', 'xmlrpc_enabled', 'template_redirect', 'rest_endpoints'] as $hook) {
            $this->assertFalse(isset(\WPTestState::$hooks[$hook]));
        }
    }

    public function testAdminAssetsKeepTheirVersionEvenWhenStrippingIsEnabled(): void
    {
        \WPTestState::$admin = true;
        (new BloatOptimizer(['bloat_remove_query_strings' => true]))->boot();

        foreach (['style_loader_src' => 'css', 'script_loader_src' => 'js'] as $filter => $extension) {
            $url = WPSC_PLUGIN_URL . "assets/{$extension}/admin.{$extension}?ver=1.2.3";
            $this->assertSame($url, apply_filters($filter, $url));
        }
    }

    public function testPublicAssetFiltersRespectTheSetting(): void
    {
        foreach ([false, true] as $enabled) {
            (new BloatOptimizer(['bloat_remove_query_strings' => $enabled]))->boot();
            $this->assertSame($enabled, isset(\WPTestState::$hooks['style_loader_src']));
            $this->assertSame($enabled, isset(\WPTestState::$hooks['script_loader_src']));
        }
    }

    public function testOnlyLocalVersionArgumentsAreStrippedWithoutRewritingTheRest(): void
    {
        $stored = new Settings(['bloat_remove_query_strings' => true]);
        (new BloatOptimizer($stored->all()))->boot();
        foreach (['style_loader_src', 'script_loader_src'] as $hook) {
            $this->assertSame('/app.js', apply_filters($hook, '/app.js?ver=1'));
            $this->assertSame('/app.js?tag=A%20B&tag=C#x', apply_filters($hook, '/app.js?tag=A%20B&ver=1&tag=C#x'));
            foreach (['/app.js#?ver=1', 'https://other.test/x.js?ver=4', '//cdn.test/x.js?ver=1', '/foo.js?v=3'] as $url) {
                $this->assertSame($url, apply_filters($hook, $url));
            }
        }
    }

    public function testCoreHookPrioritiesAndLateAdminEmojiRegistration(): void
    {
        \WPTestState::$admin = true;
        (new BloatOptimizer([
            'bloat_disable_emojis' => true, 'bloat_disable_embeds' => true, 'bloat_remove_shortlink' => true,
            'bloat_remove_wlw_rsd' => true, 'bloat_hide_wp_version' => true, 'bloat_disable_rss' => true,
        ]))->runTweaks();
        $this->assertFalse(isset(\WPTestState::$hooks['rewrite_rules_array']));
        $this->assertSame(['link'], apply_filters('tiny_mce_plugins', ['link', 'wpembed']));
        $this->assertSame('', apply_filters('the_generator', 'WordPress'));
        do_action('admin_init');
        $removed = \WPTestState::$evicted['hooks'];
        foreach ([
            'wp_head:7:print_emoji_detection_script', 'wp_enqueue_scripts:10:wp_enqueue_emoji_styles',
            'wp_print_styles:10:print_emoji_styles', 'admin_print_scripts:10:print_emoji_detection_script',
            'admin_enqueue_scripts:10:wp_enqueue_emoji_styles', 'embed_head:10:print_emoji_detection_script',
            'wp_mail:10:wp_staticize_emoji_for_email', 'wp_head:4:wp_oembed_add_discovery_links',
            'wp_head:10:wp_oembed_add_discovery_links', 'embed_oembed_html:10:wp_maybe_enqueue_oembed_host_js',
            'wp_head:10:rsd_link', 'wp_head:10:wp_generator', 'wp_head:10:wp_shortlink_wp_head',
            'template_redirect:11:wp_shortlink_header', 'wp_head:2:feed_links', 'wp_head:3:feed_links_extra',
        ] as $hook) {
            $this->assertTrue(in_array($hook, $removed, true), $hook);
        }
    }

    public function testRestrictedAuthorLookupsKeepUnrelatedRoutesAndEditors(): void
    {
        (new BloatOptimizer(['bloat_disable_user_enumeration' => true, 'bloat_disable_xmlrpc' => true]))->runTweaks();
        $routes = ['/wp/v2/users' => [], '/wp/v2/users/me' => [], '/wp/v2/users-feed' => []];
        $this->assertSame(['/wp/v2/users-feed' => []], apply_filters('rest_endpoints', $routes));
        \WPTestState::$loggedIn = true;
        $this->assertSame($routes, apply_filters('rest_endpoints', $routes));
        $this->assertTrue(isset(\WPTestState::$hooks['template_redirect'][1]));
        $this->assertFalse(apply_filters('xmlrpc_enabled', true));
        $this->assertSame(['Other' => 'v'], apply_filters('wp_headers', ['X-Pingback' => 'x', 'Other' => 'v']));
    }

    public function testSelfPingbacksMatchTheSiteBoundaryInsteadOfAStringPrefix(): void
    {
        \WPTestState::$options['test_home_path'] = '/blog';
        (new BloatOptimizer(['bloat_disable_self_pingbacks' => true]))->runTweaks();
        $other = ['https://example.test/blogger/', 'https://example.test:8443/blog/', 'https://example.test.other/blog/'];
        $links = [...$other, 'https://example.test/blog', 'http://EXAMPLE.test/blog/article/'];
        $callback = \WPTestState::$hooks['pre_ping'][10][0][0];
        $callback($links);
        $this->assertSame($other, $links);
    }

    public function testHeartbeatSelectionOnlyAffectsTheSelectedScreenAtEnqueueTime(): void
    {
        $original = $GLOBALS['pagenow'] ?? null;
        try {
            foreach ([
                ['dashboard', 'index.php', true, true], ['dashboard', 'post.php', true, false],
                ['editor', 'post-new.php', true, true], ['editor', 'index.php', true, false],
                ['admin', 'options.php', true, true], ['frontend', 'index.php', false, true],
                ['frontend', 'index.php', true, false],
            ] as [$area, $screen, $admin, $disabled]) {
                \WPTestState::reset();
                \WPTestState::$admin = $admin;
                $GLOBALS['pagenow'] = $screen;
                (new BloatOptimizer(["heartbeat_disable_{$area}" => true, 'heartbeat_frequency' => 30]))->boot();
                do_action('init');
                $this->assertSame($admin && $disabled
                    ? ['hooks' => ['admin_enqueue_scripts:10:wp_auth_check_load']]
                    : [], \WPTestState::$evicted);
                do_action($admin ? 'admin_enqueue_scripts' : 'wp_enqueue_scripts');
                $this->assertSame($disabled ? ['heartbeat'] : [], \WPTestState::$evicted['registered'] ?? []);
                $this->assertSame($disabled ? [] : ['interval' => 30], apply_filters('heartbeat_settings', []));
            }
        } finally {
            $GLOBALS['pagenow'] = $original;
        }
    }

    public function testSelectiveWooCommerceRemovalProtectsProductContentAndMiniCart(): void
    {
        $original = $GLOBALS['post'] ?? null;
        try {
            (new BloatOptimizer(['woo_unload_assets' => true]))->runTweaks();
            foreach (['<!-- wp:woocommerce/product-collection -->', '[products limit="3"]', '[add_to_cart id="1"]'] as $content) {
                $GLOBALS['post'] = (object) ['post_content' => $content];
                do_action('wp_enqueue_scripts');
            }
            $GLOBALS['post'] = null;
            \WPTestState::$checkout = true;
            do_action('wp_enqueue_scripts');
            $this->assertSame([], \WPTestState::$evicted);
            \WPTestState::$checkout = false;
            do_action('wp_enqueue_scripts');
            $this->assertSame(['woocommerce', 'wc-add-to-cart'], \WPTestState::$evicted['scripts']);
            \WPTestState::reset();
            (new BloatOptimizer(['woo_disable_cart_fragments' => true]))->runTweaks();
            do_action('wp_enqueue_scripts');
            do_action('wp_print_footer_scripts');
            $this->assertSame(['wc-cart-fragments', 'wc-cart-fragments'], \WPTestState::$evicted['scripts']);
        } finally {
            $GLOBALS['post'] = $original;
        }
    }

    public function testScriptRemovalRetainsDependenciesAndSignedInDashicons(): void
    {
        $original = $GLOBALS['wp_scripts'] ?? null;
        try {
            $jquery = (object) ['deps' => ['jquery-core', 'jquery-migrate', 'other']];
            $GLOBALS['wp_scripts'] = (object) ['registered' => ['jquery' => $jquery]];
            (new BloatOptimizer(['bloat_remove_jquery_migrate' => true, 'bloat_remove_dashicons' => true]))->runTweaks();
            \WPTestState::$loggedIn = true;
            do_action('wp_enqueue_scripts');
            $this->assertSame(['jquery-core', 'other'], array_values($jquery->deps));
            $this->assertSame([], \WPTestState::$evicted);
            \WPTestState::$loggedIn = false;
            do_action('wp_enqueue_scripts');
            $this->assertSame(['dashicons'], \WPTestState::$evicted['styles']);
        } finally {
            $GLOBALS['wp_scripts'] = $original;
        }
    }
}
