<?php

/** Exercise module registration and scheduled hooks on a disposable WordPress site. */
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Optimization\Html\HtmlDocument;
use WPSCache\Optimization\Html\InlineCssPruner;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Scheduling\PreloadScheduler;
use WPSCache\Scheduling\PreloadUrlProvider;

if (!defined('WP_CLI') || !WP_CLI || !defined('WPSC_VERSION') || is_multisite()
    || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) || wp_get_environment_type() !== 'local') {
    throw new RuntimeException('Run on a disposable single site only.');
}
$settings = new Settings(['fragment_hole_punch' => true]);
$guard = new SameOriginUrlGuard(home_url('/'));
$db = new DatabaseOptimizer($settings->all());
$images = new ImageOptimizer($settings);
$endpoint = new WPSCache\Cache\Fragment\FragmentEndpoint($settings);
$preload = new PreloadScheduler($guard, $settings);
$maintenance = new MaintenanceScheduler($db);
$modules = [
    'cli' => new WPSCache\Cli\Commands(new CacheManager(), new PreloadUrlProvider($settings, $guard), $images, $db, $settings),
    'fragment-endpoint' => $endpoint,
    'nginx' => new WPSCache\Cache\ReverseProxy\NginxCache($settings),
    'varnish' => new WPSCache\Cache\ReverseProxy\VarnishCache($settings),
    'cloudflare' => new WPSCache\Integration\Cloudflare\CloudflarePurger($settings),
    'alt-text-provider' => new WPSCache\Integration\Media\AltTextProvider($settings),
    'media-offload' => new WPSCache\Integration\Media\MediaOffloadProvider($settings),
    'performance-monitor' => new WPSCache\Monitoring\PerformanceMonitor($settings),
    'combined-assets' => new WPSCache\Optimization\Assets\AssetCombiner($settings),
    'script-manager' => new WPSCache\Optimization\Assets\ScriptManager($settings),
    'frontend-html' => WPSCache\Optimization\Html\FrontendOptimizer::fromSettings($settings),
    'rendered-css' => new WPSCache\Optimization\Html\RenderedCssOptimizer($settings),
    'adaptive-images' => new WPSCache\Optimization\Media\AdaptiveImageService($settings),
    'gravatars' => new WPSCache\Optimization\Media\GravatarCache($settings),
    'images' => $images,
    'cron-intervals' => new WPSCache\Scheduling\Intervals(),
    'maintenance-scheduler' => $maintenance,
    'preload-scheduler' => $preload,
];
$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
foreach ($modules as $id => $module) {
    $check($module->id() === $id, "Unexpected module ID for $id");
}
$maintenance->boot();
$preload->boot();
$check(has_action('wpsc_scheduled_preload', [$preload, 'runPreload']) !== false, 'Missing preload hook.');
$check(has_action('wpsc_db_cleanup', [$db, 'runScheduledCleanup']) !== false, 'Missing maintenance hook.');
do_action('wpsc_cache_cleanup');
$check(wp_next_scheduled('wpsc_cache_cleanup') !== false, 'Maintenance removed the daily task.');
$endpoint->boot();
$check(has_action('rest_api_init', [$endpoint, 'registerRoute']) !== false, 'Fragment route not registered.');
ob_start();
$endpoint->renderLoader();
$loader = ob_get_clean();
$check(str_contains($loader, 'wpsc-fragment-loader') && str_contains($loader, "credentials: 'omit'"), 'Missing visitor isolation.');
$example = '<html><head><style>.inuse{color:red}.absent{color:blue}</style></head><body><p class="inuse">Test</p></body></html>';
$pruner = new InlineCssPruner(['remove_unused_css' => true]);
$clean = HtmlDocument::transform($example, [$pruner, 'processDom']);
$check(str_contains($clean, '.inuse') && !str_contains($clean, '.absent') && str_contains($clean, 'Test'), 'DOM CSS pruning failed.');
WP_CLI::success("$checks module and hook checks passed.");
