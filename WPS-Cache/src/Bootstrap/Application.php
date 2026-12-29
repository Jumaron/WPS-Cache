<?php

declare(strict_types=1);

namespace WPSCache\Bootstrap;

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
use WPSCache\Scheduling\Intervals;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Scheduling\PreloadScheduler;
use WPSCache\Lifecycle\LifecycleManager;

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
        add_action('update_option_' . Settings::OPTION, [$this->repository, 'onUpdated'], 10, 2);
        add_action('plugins_loaded', function (): void {
            if (get_option(LifecycleManager::VERSION_OPTION, '') !== WPSC_VERSION) {
                $this->services()->lifecycle()->maybeUpgrade();
            } elseif ($this->settings->enabled('html_cache') && !is_file(WPSC_CACHE_DIR . 'runtime.php')) {
                (new EarlyCacheConfig(WPSC_CACHE_DIR . 'runtime.php'))->write($this->settings);
            }
        }, 1);
        add_action('plugins_loaded', [$this->cacheManager, 'boot'], 5);
        add_action('send_headers', static fn() => (new ApacheConfigManager())->sendSecurityHeaders());
        add_action('post_updated', [$this->cacheManager, 'clearPreviousPermalink'], 10, 3);
        add_action('save_post', [$this->cacheManager, 'clearPost']);
        add_action('before_delete_post', [$this->cacheManager, 'clearPost']);
        add_action('comment_post', [$this->cacheManager, 'clearContentCaches']);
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
        add_action(PreloadScheduler::HOOK, fn() => $this->services()->preload->runPreload());
        add_action(PreloadScheduler::BATCH_HOOK, fn() => $this->services()->preload->processBatch());
        add_action(MaintenanceScheduler::CACHE_HOOK, [$this->cacheManager, 'clearAllCaches']);
        add_action(MaintenanceScheduler::DATABASE_HOOK, fn() => $this->services()->database->runScheduledCleanup());
    }

    private function registerFeatures(): void
    {
        $settings = $this->settings;
        FrontendOptimizer::fromSettings($settings)->boot();
        (new BloatOptimizer($settings->all()))->boot();
        (new CloudflarePurger($settings))->boot();
        (new PerformanceMonitor($settings))->boot();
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
        if (is_admin()) {
            $this->services()->bootAdmin($this->images);
        }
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
