<?php

declare(strict_types=1);

namespace WPSCache\Lifecycle;

use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Config\Settings;
use WPSCache\Config\FeatureConflicts;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Infrastructure\WordPress\WpConfigManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheConfig;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Scheduling\CronHooks;
use WPSCache\Scheduling\PreloadScheduler;

final readonly class LifecycleManager
{
    public const string VERSION_OPTION = SettingsRepository::VERSION_OPTION;

    public function __construct(
        private SettingsRepository $settingsRepository,
        private CacheDirectory $cacheDirectory,
        private WpConfigManager $wpConfig,
        private DropInManager $dropIns,
        private EarlyCacheConfig $earlyCacheConfig,
        private ApacheConfigManager $apache,
        private CacheManager $cacheManager,
        private PreloadScheduler $preloadScheduler,
        private MaintenanceScheduler $maintenanceScheduler,
        private ?ObjectCacheConfig $objectCacheConfig = null,
        private ?ObjectCacheCompatibility $objectCacheCompatibility = null,
    ) {
    }

    public function activate(): void
    {
        $this->settingsRepository->installDefaults();
        $settings = $this->settingsRepository->load();
        $this->applyRuntimeConfiguration($settings, true);
        $this->maintenanceScheduler->scheduleCacheCleanup();
        $this->maintenanceScheduler->updateDatabaseSchedule($settings->all());
        $this->preloadScheduler->updateSchedule($settings->all());
        update_option(self::VERSION_OPTION, WPSC_VERSION);
    }

    public function maybeUpgrade(): void
    {
        if (get_option(self::VERSION_OPTION, '') === WPSC_VERSION) {
            return;
        }

        $this->settingsRepository->installDefaults();
        $settings = $this->settingsRepository->load();
        $this->applyRuntimeConfiguration($settings, true);

        $this->maintenanceScheduler->scheduleCacheCleanup();
        $this->maintenanceScheduler->updateDatabaseSchedule($settings->all());
        $this->preloadScheduler->updateSchedule($settings->all());
        $this->cacheManager->clearAllCaches();
        update_option(self::VERSION_OPTION, WPSC_VERSION);
    }

    public function deactivate(): void
    {
        $this->cacheManager->clearAllCaches();
        if (SettingsRepository::ownsSharedFiles()) {
            if ($this->dropIns->owns('advanced-cache.php') && $this->dropIns->removeAdvancedCache()
                && !isset(FeatureConflicts::detect()['html_cache'])) {
                $this->wpConfig->disableCache();
            }
            if ($this->dropIns->removeObjectCache()) {
                $this->objectCacheConfig?->remove();
            }
            $this->apache->removeConfiguration();
        }
        $this->preloadScheduler->unschedule();
        $this->maintenanceScheduler->unschedule();
        wp_clear_scheduled_hook('wpsc_uptime_check');
        wp_clear_scheduled_hook('wpsc_image_background_optimize');
        wp_clear_scheduled_hook(CronHooks::GRAVATARS);
        delete_option('wpsc_gravatar_queue');
    }

    public function watchPageCacheFlag(): void
    {
        // A host may define WP_CACHE outside wp-config.php. Only repair a
        // simple declaration that actually existed before the provider save.
        if ($this->wpConfig->hasCacheFlag()) {
            add_action('shutdown', [$this, 'restorePageCacheFlag'], 90, 0);
        }
    }

    public function restorePageCacheFlag(): void
    {
        if ($this->dropIns->owns('advanced-cache.php') && $this->settingsRepository->load()->enabled('html_cache')
            && !$this->wpConfig->restoreMissingCacheFlag()) {
            error_log('[WPS-Cache] Could not restore WP_CACHE after a provider updated wp-config.php.');
        }
    }

    public function refreshPageOwner(?Settings $previous = null): void
    {
        $settings = $this->settingsRepository->load();
        if ($previous?->string('db_schedule') !== $settings->string('db_schedule')) {
            $this->maintenanceScheduler->updateDatabaseSchedule($settings->all());
        }
        if ($previous && $previous->enabled('rest_cache') !== $settings->enabled('rest_cache')) {
            (new RestResponseCache($settings))->purge();
        }
        // Pages generated before a plugin switch may carry obsolete rewrites.
        $this->cacheManager->clearHtmlCache();
        if ($previous?->enabled('html_cache') === $settings->enabled('html_cache')) {
            // An asset-only edit must not recreate shared files or restart a running preload.
            return;
        }
        $this->preloadScheduler->updateSchedule($settings->all());
        if (!SettingsRepository::ownsSharedFiles()) {
            return;
        }
        $ready = $this->cacheDirectory->prepare() && $this->earlyCacheConfig->write($settings);
        $this->reconcilePageCache($settings, $ready);
    }

    /** @param array<string, mixed> $values */
    public function settingsUpdated(array $values): void
    {
        $settings = new Settings($values);
        if (!$settings->enabled('gravatar_local_cache')) {
            wp_clear_scheduled_hook(CronHooks::GRAVATARS);
            delete_option('wpsc_gravatar_queue');
        }
        $this->applyRuntimeConfiguration($settings);
        // Old HTML may contain a previous CDN origin, script policy or image profile.
        $this->cacheManager->clearHtmlCache();
        if ($this->cacheManager->get('rest') !== null || $settings->enabled('rest_cache')) {
            (new RestResponseCache($settings))->purge();
        }
        $this->preloadScheduler->updateSchedule($settings->all());
        $this->maintenanceScheduler->updateDatabaseSchedule($settings->all());
    }

    private function applyRuntimeConfiguration(Settings $settings, bool $refreshDropIns = false): void
    {
        if (!SettingsRepository::ownsSharedFiles()) {
            return;
        }
        $cacheDirectoryReady = $this->cacheDirectory->prepare();
        if (!$cacheDirectoryReady) {
            error_log('[WPS-Cache] Failed to prepare the cache directory.');
        }
        $earlyConfigurationReady = $cacheDirectoryReady && $this->earlyCacheConfig->write($settings);
        if (!$earlyConfigurationReady) {
            error_log('[WPS-Cache] Failed to write the early-cache runtime configuration.');
        }
        $this->reconcileObjectCache($settings, $refreshDropIns);
        $this->reconcilePageCache($settings, $earlyConfigurationReady);
    }

    private function reconcileObjectCache(Settings $settings, bool $refresh): void
    {
        if ($this->dropIns->objectCacheConflict() !== null) {
            return;
        }
        if (!$settings->enabled('redis_cache') && !$settings->enabled('memcached_cache')) {
            if (!$this->dropIns->owns('object-cache.php') || $this->dropIns->removeObjectCache()) {
                $this->objectCacheConfig?->remove();
            }
            return;
        }

        if ($this->objectCacheConfig === null || $this->objectCacheCompatibility === null) {
            error_log('[WPS-Cache] Object-cache preflight is unavailable.');
            return;
        }

        $backend = $settings->enabled('memcached_cache') ? 'memcached' : 'redis';
        if (!$refresh && $this->dropIns->installedObjectCacheBackend() === $backend && $this->objectCacheConfig->matches($settings)) {
            return;
        }

        $check = $this->objectCacheCompatibility->inspect($settings);
        if (!$check->compatible() || $check->backend === null) {
            error_log('[WPS-Cache] Object-cache configuration rejected: ' . $check->message());
        } elseif (!$this->objectCacheConfig->write($settings)) {
            error_log('[WPS-Cache] Failed to write verified object-cache runtime configuration.');
        } elseif (!$this->dropIns->installObjectCache($check->backend)) {
            error_log('[WPS-Cache] Could not install the verified ' . $check->backend . ' object-cache.php drop-in.');
        }
    }

    private function reconcilePageCache(Settings $settings, bool $earlyConfigurationReady): void
    {
        if (isset(FeatureConflicts::detect()['html_cache'])) {
            // Leave WP_CACHE and foreign files in place. Relinquish only our own reader.
            if ($this->dropIns->owns('advanced-cache.php')) {
                $this->dropIns->removeAdvancedCache();
            }
            $this->apache->removeConfiguration();
            return;
        }
        if ($settings->enabled('html_cache')) {
            $this->apache->applyConfiguration();
            $enabled = defined('WP_CACHE') && WP_CACHE;
            if (!$earlyConfigurationReady) {
                error_log('[WPS-Cache] Page-cache drop-in was not changed because its runtime directory is unavailable.');
            } elseif (($dropInIssue = $this->dropIns->advancedCacheInstallationIssue()) !== null) {
                error_log('[WPS-Cache] ' . $dropInIssue);
            } elseif (!$enabled && !$this->wpConfig->isWritable()) {
                error_log('[WPS-Cache] Page-cache drop-in was not changed because wp-config.php is not writable.');
            } elseif (!$this->dropIns->installAdvancedCache()) {
                error_log('[WPS-Cache] Could not install advanced-cache.php after its preflight passed.');
            } elseif (!$enabled && !$this->wpConfig->enableCache()) {
                error_log('[WPS-Cache] Could not enable WP_CACHE automatically.');
            }
            return;
        }

        $this->apache->removeConfiguration();
        if ($this->dropIns->owns('advanced-cache.php') && $this->dropIns->removeAdvancedCache()) {
            $this->wpConfig->disableCache();
        }
    }
}
