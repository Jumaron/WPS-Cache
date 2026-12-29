<?php

declare(strict_types=1);

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\WpConfigManager;
use WPSCache\Lifecycle\LifecycleManager;
use WPSCache\Monitoring\PerformanceMonitor;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Scheduling\PreloadScheduler;

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/autoload.php';

$dropIns = new DropInManager(__DIR__ . '/includes', WP_CONTENT_DIR);
if ($dropIns->owns('advanced-cache.php') && $dropIns->removeAdvancedCache()) {
    (new WpConfigManager(WpConfigManager::path()))->disableCache();
}
$dropIns->removeObjectCache();
CacheDirectory::removeTree(WP_CONTENT_DIR . '/cache/wps-cache');
(new ApacheConfigManager())->removeConfiguration();

foreach ([
    Settings::OPTION, LifecycleManager::VERSION_OPTION, 'wpsc_last_preload', 'wpsc_preload_queue',
    'wpsc_rest_cache_keys', 'wpsc_settings_history', 'wpsc_image_stats', 'wpsc_rum_metrics',
    'wpsc_uptime_history', 'wpsc_lcp_images', 'wpsc_above_fold_images', 'wpsc_image_background_cursor',
] as $option) {
    delete_option($option);
}

delete_transient('wpsc_stats_cache');
delete_transient('wpsc_admin_notices');
if (is_multisite()) {
    delete_site_option('wpsc_network_settings_enabled');
    delete_site_option('wpsc_network_settings');
}

foreach ([
    MaintenanceScheduler::CACHE_HOOK, MaintenanceScheduler::DATABASE_HOOK,
    PreloadScheduler::HOOK, PreloadScheduler::BATCH_HOOK,
    PerformanceMonitor::UPTIME_HOOK, ImageOptimizer::BACKGROUND_HOOK,
] as $hook) {
    wp_clear_scheduled_hook($hook);
}
