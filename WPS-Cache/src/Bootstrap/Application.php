<?php

declare(strict_types=1);

namespace WPSCache\Bootstrap;

use WPSCache\Admin\AdminPanelManager;
use WPSCache\Admin\ImageActionController;
use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Object\RedisObjectCache;
use WPSCache\Cache\Object\MemcachedObjectCache;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Cache\ReverseProxy\NginxCache;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Cache\Fragment\FragmentEndpoint;
use WPSCache\Cli\Commands;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Integration\Cloudflare\CloudflarePurger;
use WPSCache\Integration\WooCommerce\CacheBypass;
use WPSCache\Integration\Media\AltTextProvider;
use WPSCache\Integration\Media\MediaOffloadProvider;
use WPSCache\Monitoring\PerformanceMonitor;
use WPSCache\Optimization\Assets\CssMinifier;
use WPSCache\Optimization\Assets\AssetCombiner;
use WPSCache\Optimization\Assets\ScriptManager;
use WPSCache\Optimization\Assets\JsMinifier;
use WPSCache\Optimization\Html\FrontendOptimizer;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Optimization\Media\GravatarCache;
use WPSCache\Optimization\Navigation\SpeculativeLoader;
use WPSCache\Optimization\WordPress\BloatOptimizer;
use WPSCache\Scheduling\CronHooks;
use WPSCache\Scheduling\Intervals;
use WPSCache\Scheduling\MaintenanceScheduler;

/** Wire the request once. Keep maintenance, upgrades and admin UI off the normal read path. */
final class Application
{
    private static ?self $instance = null;
    private readonly Settings $settings;
    private readonly CacheManager $cacheManager;
    private readonly ImageOptimizer $images;
    private ?RuntimeServices $services = null;

    private function __construct(private readonly SettingsRepository $repository)
    {
        $this->settings = $repository->load();
        $this->cacheManager = new CacheManager();
        $this->images = new ImageOptimizer($this->settings);
    }

    public static function boot(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $app = new self(new SettingsRepository());
        self::$instance = $app;
        try {
            self::registerCacheModules($app->cacheManager, $app->settings);
            $app->registerHooks();
            $app->registerFeatures();
        } catch (\Throwable $error) {
            self::$instance = null;
            throw $error;
        }

        return $app;
    }

    private function services(): RuntimeServices
    {
        return $this->services ??= new RuntimeServices($this->repository, $this->settings, $this->cacheManager);
    }

    private function registerHooks(): void
    {
        add_filter('sanitize_option_' . Settings::OPTION, [$this->repository, 'protectObjectCache'], 20);
        add_filter('sanitize_option_wpsc_network_settings', [$this->repository, 'protectObjectCache'], 20);
        add_action('update_option_' . Settings::OPTION, [$this->repository, 'onUpdated'], 10, 2);
        add_action('plugins_loaded', function (): void {
            if (get_option(SettingsRepository::VERSION_OPTION, '') !== WPSC_VERSION) {
                $this->services()->lifecycle()->maybeUpgrade();
            } elseif ($this->settings->enabled('html_cache') && !is_file(WPSC_CACHE_DIR . 'runtime.php')
                && SettingsRepository::ownsSharedFiles()) {
                (new EarlyCacheConfig(WPSC_CACHE_DIR . 'runtime.php'))->write($this->settings);
            }
        }, 1);
        add_action('plugins_loaded', [$this->cacheManager, 'boot'], 5);
        add_action('send_headers', static fn() => (new ApacheConfigManager())->sendSecurityHeaders());
        add_action('admin_bar_menu', static fn($bar) => AdminPanelManager::registerAdminBarNode($bar), 99);
        add_action('pre_post_update', [$this->cacheManager, 'rememberPermalink']);
        add_action('post_updated', [$this->cacheManager, 'clearPreviousPermalink'], 10, 3);
        foreach (['add_term_relationship', 'delete_term_relationships'] as $hook) {
            add_action($hook, [$this->cacheManager, 'rememberTerms'], 10, 3);
        }
        add_action('deleted_term_relationships', [$this->cacheManager, 'termsChanged'], 10, 3);
        add_action('set_object_terms', [$this->cacheManager, 'termsChanged'], 10, 4);
        add_action('save_post', [$this->cacheManager, 'clearPost']);
        add_action('before_delete_post', [$this->cacheManager, 'beforeDeletePost'], 10, 2);
        add_action('wp_update_comment_count', [$this->cacheManager, 'commentCountChanged'], 10, 3);
        add_action('edit_comment', [$this->cacheManager, 'commentEdited'], 10, 2);
        add_action('wpsc_css_profile_updated', [$this->cacheManager, 'clearUrl']);
        foreach ([
            'wpsc_clear_cache', 'switch_theme', 'customize_save',
            'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete',
        ] as $hook) {
            add_action($hook, [$this->cacheManager, 'clearAllCaches']);
        }

        add_action('wpscac_settings_updated', fn(array $values) => $this->services()->lifecycle()->settingsUpdated($values));
        register_activation_hook(WPSC_PLUGIN_FILE, fn() => $this->services()->lifecycle()->activate());
        register_deactivation_hook(WPSC_PLUGIN_FILE, fn() => $this->services()->lifecycle()->deactivate());

        (new Intervals())->boot();
        add_action(CronHooks::PRELOAD, fn() => $this->services()->preload->runPreload());
        add_action(CronHooks::PRELOAD_BATCH, fn() => $this->services()->preload->processBatch());
        $cleanup = fn() => MaintenanceScheduler::cleanupCache($this->settings);
        add_action(CronHooks::CACHE, $cleanup);
        add_action(CronHooks::CACHE_BATCH, $cleanup);
        $database = fn() => $this->services()->database->runScheduledCleanup();
        add_action(CronHooks::DATABASE, $database);
        add_action(CronHooks::DATABASE_BATCH, $database);
    }

    private function registerFeatures(): void
    {
        $settings = $this->settings;
        FrontendOptimizer::fromSettings($settings)->boot();
        (new BloatOptimizer($settings->all()))->boot();
        if ($settings->enabled('cf_enable')) {
            (new CloudflarePurger($settings))->boot();
        } else {
            // A settings save can turn the edge rule on for the first time.
            add_action('wpscac_settings_updated', static function (array $values) use ($settings): void {
                if (!empty($values['cf_enable'])) {
                    (new CloudflarePurger($settings))->syncEdgeRule($values);
                }
            }, 20);
        }
        if ($settings->enabled('rum_enable') || $settings->enabled('uptime_monitor')) {
            (new PerformanceMonitor($settings))->boot();
        } else {
            add_action('rest_api_init', static fn() => (new PerformanceMonitor($settings))->registerRoutes());
            add_action('wpscac_settings_updated', static fn(array $values) => (new PerformanceMonitor($settings))->updateSchedule($values), 30);
        }
        $this->images->boot();

        if ($settings->enabled('speculative_loading')) {
            (new SpeculativeLoader($settings->all()))->boot();
        }
        foreach ([
            'gravatar_local_cache' => GravatarCache::class,
            'asset_unload_rules' => ScriptManager::class,
            'image_ai_alt_provider' => AltTextProvider::class,
            'media_offload_provider' => MediaOffloadProvider::class,
            'fragment_hole_punch' => FragmentEndpoint::class,
        ] as $key => $module) {
            if ($settings->enabled($key)) {
                (new $module($settings))->boot();
            }
        }

        if (defined('WP_CLI') && WP_CLI) {
            $services = $this->services();
            (new Commands($this->cacheManager, $services->preload->provider(), $this->images, $services->database, $settings))->boot();
        }
        if (!is_admin()) {
            return;
        }
        if (defined('DOING_AJAX') && DOING_AJAX) {
            // Heartbeat, unrelated plugins and signed image reads need no settings UI.
            $action = $_REQUEST['action'] ?? '';
            if (in_array($action, ['wpsc_image_batch', 'wpsc_image_optimize', 'wpsc_image_restore'], true)) {
                (new ImageActionController($this->images))->boot();
            } elseif (in_array($action, ['wpsc_get_preload_urls', 'wpsc_process_preload_url', 'wpsc_manual_db_cleanup'], true)) {
                $this->services()->bootActions();
            }
            return;
        }
        $this->services()->bootAdmin();
    }

    private static function registerCacheModules(CacheManager $manager, Settings $settings): void
    {
        if ($settings->enabled('html_cache')) {
            $manager->register(new PageCache($settings, new CacheBypass($settings)));
        }
        if ($settings->enabled('memcached_cache')) {
            $manager->register(new MemcachedObjectCache($settings));
        } elseif ($settings->enabled('redis_cache')) {
            $manager->register(new RedisObjectCache(
                $settings,
                defined('WP_REDIS_HOST') ? (string) WP_REDIS_HOST : $settings->string('redis_host'),
                defined('WP_REDIS_PORT') ? (int) WP_REDIS_PORT : $settings->integer('redis_port'),
                defined('WP_REDIS_DATABASE') ? (int) WP_REDIS_DATABASE : $settings->integer('redis_db'),
                1.0,
                1.0,
                defined('WP_REDIS_PASSWORD') ? (string) WP_REDIS_PASSWORD : $settings->string('redis_password'),
                defined('WP_REDIS_PREFIX') ? (string) WP_REDIS_PREFIX : $settings->string('redis_prefix'),
            ));
        }
        if ($settings->enabled('varnish_cache')) {
            $manager->register(new VarnishCache(
                $settings,
                $settings->string('varnish_host'),
                $settings->integer('varnish_port'),
                $settings->integer('cache_lifetime'),
            ));
        }
        if ($settings->enabled('nginx_cache')) {
            $manager->register(new NginxCache($settings));
        }
        if ($settings->enabled('rest_cache')) {
            $manager->register(new RestResponseCache($settings));
        }
        if ($settings->enabled('css_minify')) {
            $manager->register(new CssMinifier($settings));
        }
        if ($settings->enabled('js_minify')) {
            $manager->register(new JsMinifier($settings));
        }
        if ($settings->enabled('css_combine') || $settings->enabled('js_combine')) {
            $manager->register(new AssetCombiner($settings));
        }
    }
}
