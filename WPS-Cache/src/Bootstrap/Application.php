<?php

declare(strict_types=1);

namespace WPSCache\Bootstrap;

use WPSCache\Admin\AdminPanelManager;
use WPSCache\Admin\ImageActionController;
use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Object\AdminListCache;
use WPSCache\Cache\Object\RedisObjectCache;
use WPSCache\Cache\Object\MemcachedObjectCache;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Cache\ReverseProxy\NginxCache;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Cache\Fragment\FragmentEndpoint;
use WPSCache\Cli\Commands;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Integration\Cloudflare\CloudflarePurger;
use WPSCache\Integration\LiteSpeed\PageInvalidator;
use WPSCache\Integration\WooCommerce\CacheBypass;
use WPSCache\Integration\WooCommerce\CustomerDataStore;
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
    private bool $providerRefreshQueued = false;
    private bool $reloadW3Config = false;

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
        add_filter('pre_update_option_' . Settings::OPTION, [$this->repository, 'preserveLocked'], 10, 2);
        add_filter('pre_update_site_option_wpsc_network_settings', [$this->repository, 'preserveLocked'], 10, 2);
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
        add_action('wpscac_settings_updated', function (array $values): void {
            // LiteSpeed can load after WPS Cache.
            if (defined('LITESPEED_ALLOWED') && LITESPEED_ALLOWED) {
                PageInvalidator::settingsUpdated($this->settings, $values);
            }
        }, 20);
        // LiteSpeed rewrites wp-config.php after settings saves and W3 Total
        // Cache can remove WP_CACHE on deactivation even with page caching off.
        foreach (['litespeed_update_confs', 'activate_litespeed-cache/litespeed-cache.php',
            'deactivate_litespeed-cache/litespeed-cache.php', 'deactivate_w3-total-cache/w3-total-cache.php'] as $hook) {
            add_action($hook, function (): void {
                if (defined('WP_CACHE') && WP_CACHE && SettingsRepository::ownsSharedFiles()) {
                    $this->services()->lifecycle()->watchPageCacheFlag();
                }
            }, 1, 0);
        }
        // The early page reader runs before normal plugins. Refresh its policy on ownership changes.
        foreach (['update_option_active_plugins', 'update_site_option_active_sitewide_plugins', 'update_option_wpo_cache_config',
            'update_site_option_wpo_cache_config', 'update_option_litespeed.conf.cache',
            'add_option_wpo_cache_config', 'add_site_option_wpo_cache_config', 'add_option_litespeed.conf.cache',
            'add_option_WpFastestCache', 'update_option_WpFastestCache', 'delete_option_WpFastestCache',
            'add_site_option_litespeed.conf.cache', 'update_site_option_litespeed.conf.cache',
            'delete_option_litespeed.conf.cache', 'delete_site_option_litespeed.conf.cache',
            'delete_option_wpo_cache_config', 'delete_site_option_wpo_cache_config'] as $hook) {
            add_action($hook, [$this, 'refreshProviderSettings'], 20, 0);
        }
        // Coalesce a multi-option save and ignore unrelated WordPress writes.
        $watched = FeatureConflicts::watchedOptions();
        if ($watched) {
            $keys = array_fill_keys($watched, true);
            $changed = function (string $name) use ($keys): void {
                if (isset($keys[$name])) {
                    $this->queueProviderRefresh();
                }
            };
            foreach (['added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option'] as $hook) {
                add_action($hook, $changed, 20, 1);
            }
        }
        add_action('w3tc_config_save', function (object $config): void {
            if (class_exists(\W3TC\Dispatcher::class, false) && !$config->is_preview()) {
                // W3TC's admin can save a separate Config instance. Its action
                // fires before the file is written, so reload only at shutdown.
                $this->reloadW3Config = $config !== \W3TC\Dispatcher::config();
                $this->queueProviderRefresh();
            }
        });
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

    private function queueProviderRefresh(): void
    {
        if (!$this->providerRefreshQueued) {
            $this->providerRefreshQueued = true;
            add_action('shutdown', fn() => $this->refreshProviderSettings($this->settings), 20, 0);
        }
    }

    public function refreshProviderSettings(?Settings $previous = null): void
    {
        $plugin = plugin_basename(WPSC_PLUGIN_FILE);
        if (!in_array($plugin, (array) get_option('active_plugins', []), true)
            && !(is_multisite() && isset(get_site_option('active_sitewide_plugins', [])[$plugin]))) {
            return;
        }
        if ($this->reloadW3Config) {
            \W3TC\Dispatcher::reset_config();
            $this->reloadW3Config = false;
        }
        $this->services()->lifecycle()->refreshPageOwner($previous);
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
            if (defined('WP_Object_Cache::WPSC_USER_META_GENERATION') && wp_using_ext_object_cache()
                && $settings->enabled('redis_cache') && $settings->enabled('woo_support')
                && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !wp_doing_cron()) {
                add_filter('woocommerce_customer_data_store', static function ($store) {
                    if ($store !== 'WC_Customer_Data_Store' || !doing_action('init') || !is_user_logged_in()
                        || isset($_GET['wc-ajax']) || isset($_GET['rest_route']) || wp_doing_ajax()
                        || (defined('REST_REQUEST') && REST_REQUEST) || !defined('WC_VERSION')
                        || !str_starts_with(WC_VERSION, '11.') || !class_exists($store)) {
                        return $store;
                    }
                    return CustomerDataStore::class;
                }, PHP_INT_MAX);
            }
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
        if (defined('WP_Object_Cache::WPSC_BACKEND') && wp_using_ext_object_cache()
            && ($settings->enabled('redis_cache') || $settings->enabled('memcached_cache'))) {
            (new AdminListCache())->boot();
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
