<?php

declare(strict_types=1);

namespace WPSCache\Bootstrap;

use WPSCache\Admin\AdminPanelManager;
use WPSCache\Admin\CacheActionController;
use WPSCache\Admin\DatabaseCleanupController;
use WPSCache\Admin\ImageActionController;
use WPSCache\Admin\SettingsTransferController;
use WPSCache\Admin\NetworkController;
use WPSCache\Admin\Settings\SettingsController;
use WPSCache\Admin\Settings\SettingsValidator;
use WPSCache\Admin\UI\NoticeManager;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Infrastructure\Server\ApacheConfigManager;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Infrastructure\WordPress\ObjectCacheConfig;
use WPSCache\Infrastructure\WordPress\WpConfigManager;
use WPSCache\Lifecycle\LifecycleManager;
use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Scheduling\PreloadScheduler;

/** Request-scoped collaborators for admin, WP-CLI, cron and lifecycle operations. */
final class RuntimeServices
{
    public readonly DatabaseOptimizer $database;
    public readonly PreloadScheduler $preload;
    private readonly SameOriginUrlGuard $guard;
    private readonly DropInManager $dropIns;
    private readonly ObjectCacheConfig $objectConfig;
    private readonly ObjectCacheCompatibility $compatibility;
    private ?LifecycleManager $lifecycle = null;

    public function __construct(
        private readonly SettingsRepository $repository,
        Settings $settings,
        private readonly CacheManager $cache,
    ) {
        $this->guard = new SameOriginUrlGuard(home_url('/'));
        $this->database = new DatabaseOptimizer($settings->all());
        $this->preload = new PreloadScheduler($this->guard, $settings);
        $this->dropIns = new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR);
        $runtime = WPSC_CACHE_DIR . 'object-runtime.php';
        $this->objectConfig = new ObjectCacheConfig($runtime);
        $this->compatibility = new ObjectCacheCompatibility($this->dropIns, $runtime);
    }

    public function lifecycle(): LifecycleManager
    {
        return $this->lifecycle ??= new LifecycleManager(
            $this->repository,
            new CacheDirectory(WPSC_CACHE_DIR),
            new WpConfigManager(WpConfigManager::path()),
            $this->dropIns,
            new EarlyCacheConfig(WPSC_CACHE_DIR . 'runtime.php'),
            new ApacheConfigManager(),
            $this->cache,
            $this->preload,
            new MaintenanceScheduler($this->cache, $this->database),
            $this->objectConfig,
            $this->compatibility,
        );
    }

    public function bootAdmin(ImageOptimizer $images): void
    {
        $notices = new NoticeManager();
        $validator = new SettingsValidator($this->compatibility, $this->dropIns, WpConfigManager::path());
        new AdminPanelManager($this->cache, $this->database, $notices, $this->dropIns, $this->compatibility);
        (new SettingsController($validator))->boot();
        (new CacheActionController(
            $this->cache,
            $this->dropIns,
            $notices,
            $this->guard,
            $this->preload->provider(),
            $this->compatibility,
            $this->objectConfig,
        ))->boot();
        (new DatabaseCleanupController($this->database))->boot();
        (new ImageActionController($images))->boot();
        (new SettingsTransferController())->boot();
        (new NetworkController())->boot();
    }
}
