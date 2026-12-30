<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Config;

use WPSCache\Admin\Settings\SettingsValidator;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheConflict;
use WPSCache\Tests\Framework\TestCase;

final class FeatureConflictsTest extends TestCase
{
    public function testPageAndObjectCacheLocksAreIndependent(): void
    {
        \WPTestState::$externalObjectCache = false;
        $repo = new SettingsRepository();
        $dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
        $profile = ['html_cache' => true, 'cache_lifetime' => 1200, 'preload_interval' => 'hourly', 'redis_cache' => true];
        update_option(Settings::OPTION, $profile);
        foreach ([false, true] as $page) {
            foreach ([false, true] as $object) {
                update_option('active_plugins', array_values(array_filter([
                    $page ? 'cache-enabler/cache-enabler.php' : null,
                    $object ? 'redis-cache/redis-cache.php' : null,
                ])));
                $settings = $repo->load();
                $this->assertSame(!$page, $settings->enabled('html_cache'));
                $this->assertSame($page ? 'disabled' : 'hourly', $settings->string('preload_interval'));
                $this->assertSame(!$object, $settings->enabled('redis_cache'));
                $this->assertSame($object ? ObjectCacheConflict::RedisPlugin : null, $dropIns->objectCacheConflict());
                $this->assertSame($profile, get_option(Settings::OPTION));
            }
        }
    }

    public function testMultiPurposePluginsLockOnlyTheConfiguredLayer(): void
    {
        \WPTestState::$externalObjectCache = false;
        $dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
        update_option('active_plugins', ['litespeed-cache/litespeed-cache.php']);
        foreach ([0, 1] as $page) {
            foreach ([0, 1] as $object) {
                update_option('litespeed.conf.cache', $page);
                update_option('litespeed.conf.object', $object);
                $this->assertSame((bool) $page, isset(FeatureConflicts::detect()['html_cache']));
                $this->assertSame($object ? ObjectCacheConflict::LiteSpeed : null, $dropIns->objectCacheConflict());
            }
        }
        update_option('active_plugins', ['wp-fastest-cache/wpFastestCache.php']);
        update_option('WpFastestCache', '{"wpFastestCacheMinifyCss":"on"}');
        $locks = FeatureConflicts::detect();
        $this->assertTrue(isset($locks['css_minify']));
        $this->assertFalse(isset($locks['html_cache']));
        update_option('WpFastestCache', '{"wpFastestCacheStatus":"on"}');
        $this->assertTrue(isset(FeatureConflicts::detect()['html_cache']));
        $this->assertSame(null, $dropIns->objectCacheConflict());
    }

    public function testRuntimeMasksOnlyOverlappingModulesAndKeepsPreferences(): void
    {
        $profile = ['css_minify' => true, 'js_delay' => true, 'html_minify' => true, 'media_lazy_load' => true];
        update_option(Settings::OPTION, $profile);
        update_option('active_plugins', ['autoptimize/autoptimize.php']);
        update_option('autoptimize_js', 0);
        update_option('autoptimize_html', 0);
        $repo = new SettingsRepository();
        $settings = $repo->load();
        $this->assertFalse($settings->enabled('css_minify'));
        $this->assertTrue($settings->enabled('js_delay'));
        $this->assertTrue($settings->enabled('html_minify'));
        $this->assertTrue($settings->enabled('media_lazy_load'));
        $this->assertSame($profile, get_option(Settings::OPTION));
        update_option('autoptimize_imgopt_settings', ['autoptimize_imgopt_checkbox_field_3' => 1]);
        $this->assertFalse($repo->load()->enabled('media_lazy_load'));
        update_option('active_plugins', []);
        $this->assertTrue($repo->load()->enabled('css_minify'));
    }

    public function testLocksAreEnforcedOnPartialAndDirectSaves(): void
    {
        $saved = ['cdn_enable' => false, 'cdn_url' => 'https://previous.example'];
        update_option(Settings::OPTION, $saved);
        update_option('active_plugins', ['cdn-enabler/cdn-enabler.php', 'disable-emojis/disable-emojis.php']);
        $submitted = ['cdn_enable' => true, 'cdn_url' => 'https://new.example', 'bloat_disable_emojis' => true, 'cache_lifetime' => 1200];
        $clean = (new SettingsValidator())->sanitizeSettings($submitted);
        $this->assertFalse($clean['cdn_enable']);
        $this->assertFalse($clean['bloat_disable_emojis']);
        $this->assertSame($saved['cdn_url'], $clean['cdn_url']);
        $this->assertSame(1200, $clean['cache_lifetime']);
        $direct = (new SettingsRepository())->preserveLocked($submitted, $saved);
        $this->assertSame($saved['cdn_url'], $direct['cdn_url']);
        $this->assertFalse(isset($direct['bloat_disable_emojis']));
    }

    public function testPageAndImageProvidersLeaveUnrelatedFeaturesAvailable(): void
    {
        update_option('active_plugins', ['cache-enabler/cache-enabler.php', 'ewww-image-optimizer/ewww-image-optimizer.php']);
        $settings = (new SettingsRepository())->load();
        $this->assertFalse($settings->enabled('html_cache'));
        $this->assertSame('disabled', $settings->string('preload_interval'));
        $this->assertFalse($settings->enabled('image_generate_webp'));
        $locks = FeatureConflicts::detect();
        foreach (['redis_cache', 'rest_cache', 'media_offload_provider', 'image_ai_alt_provider', 'media_lazy_load', 'enable_metrics'] as $key) {
            $this->assertFalse(isset($locks[$key]));
        }
        foreach (['cache_logged_in_roles', 'preload_interval', 'image_background_optimization'] as $key) {
            $this->assertTrue(isset($locks[$key]));
        }
    }

    public function testOptionalCacheAndMaintenanceModulesOnlyLockWhenConfigured(): void
    {
        update_option('active_plugins', ['wp-optimize/wp-optimize.php']);
        $this->assertSame([], FeatureConflicts::detect());
        update_option('wp-optimize-schedule', 'true');
        update_option('wpo_cache_config', ['enable_page_caching' => true]);
        update_option('wpo_minify_config', ['enabled' => true, 'enable_js' => false]);
        $locks = FeatureConflicts::detect();
        $this->assertTrue(isset($locks['html_cache'], $locks['css_minify'], $locks['db_schedule']));
        $this->assertFalse(isset($locks['js_minify']));
        $this->assertFalse(isset($locks['db_clean_revisions']));
    }

    public function testFocusedOwnersLeaveIndependentOperationsAvailable(): void
    {
        update_option('active_plugins', [
            'webp-express/webp-express.php', 'nginx-helper/nginx-helper.php',
            'amazon-s3-and-cloudfront/wordpress-s3.php', 'async-javascript/async-javascript.php',
            'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php', 'host-webfonts-local/host-webfonts-local.php',
        ]);
        $locks = FeatureConflicts::detect();
        foreach (['image_generate_webp', 'nginx_cache',
            'media_offload_s3', 'js_defer', 'js_delay', 'cf_enable', 'font_localize_google'] as $setting) {
            $this->assertTrue(isset($locks[$setting]));
        }
        foreach (['image_generate_avif', 'image_adaptive_delivery', 'image_optimize_upload', 'image_ai_alt_provider', 'varnish_cache', 'js_minify', 'cdn_enable',
            'font_preload_urls', 'html_cache', 'redis_cache'] as $setting) {
            $this->assertFalse(isset($locks[$setting]));
        }
        foreach ($locks as $key => $message) {
            $this->assertTrue(array_key_exists($key, Settings::defaults()));
        }
    }

    public function testDormantLiteSpeedOptionsDoNotLockOtherFeatures(): void
    {
        update_option('active_plugins', ['litespeed-cache/litespeed-cache.php']);
        foreach (['cache-rest', 'media-add_missing_sizes', 'media-lqip', 'optm-ucss', 'img_optm-ori', 'guest_optm'] as $flag) {
            update_option('litespeed.conf.' . $flag, '1');
        }
        update_option('litespeed.conf.optm-html_lazy', '[]');
        $this->assertSame([], FeatureConflicts::detect());
        foreach (['cache', 'media-lazy', 'optm-css_comb', 'optm-js_min', 'misc-heartbeat_back'] as $flag) {
            update_option('litespeed.conf.' . $flag, '1');
        }
        $locks = FeatureConflicts::detect();
        foreach (['html_cache', 'rest_cache', 'media_lazy_load', 'media_lqip', 'media_add_dimensions', 'css_combine',
            'css_linked_prune', 'js_minify', 'heartbeat_disable_admin', 'heartbeat_disable_dashboard'] as $key) {
            $this->assertTrue(isset($locks[$key]));
        }
        foreach (['media_lazy_load_video', 'media_lazy_load_iframes', 'media_youtube_facade', 'media_lazy_backgrounds',
            'js_delay', 'js_combine', 'excluded_css_minify', 'excluded_js_minify', 'css_minify', 'css_async',
            'image_optimize_upload', 'heartbeat_disable_frontend', 'heartbeat_disable_editor'] as $key) {
            $this->assertFalse(isset($locks[$key]));
        }
        update_option('litespeed.conf.debug-disable_all', '1');
        $this->assertSame([], FeatureConflicts::detect());
    }

    public function testAssetOperationsKeepSharedExclusionsUntilBothAreClaimed(): void
    {
        update_option('active_plugins', ['wp-fastest-cache/wpFastestCache.php', 'wp-optimize/wp-optimize.php']);
        update_option('WpFastestCache', '{"wpFastestCacheMinifyCss":"on","wpFastestCacheCombineJs":"on"}');
        $settings = ['css_minify' => true, 'css_combine' => true, 'js_minify' => true, 'js_combine' => true,
            'excluded_css_minify' => ['theme'], 'excluded_js_minify' => ['legacy'], 'js_delay' => true, 'css_async' => true];
        $this->assertSame(array_replace($settings, ['css_minify' => false, 'js_combine' => false]), FeatureConflicts::effective($settings));
        update_option('wpo_minify_config', ['enabled' => true, 'enable_css_minification' => false, 'enable_merging_of_css' => true]);
        $locks = FeatureConflicts::detect();
        $this->assertTrue(isset($locks['excluded_css_minify'], $locks['excluded_js_minify']));
        $this->assertFalse(isset($locks['css_async']));
        $this->assertFalse(isset($locks['js_delay']));
        $this->assertFalse(isset($locks['html_cache']));
    }
}
