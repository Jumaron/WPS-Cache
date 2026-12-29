<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Cache\CacheManager;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;

final readonly class DashboardTab implements SettingsTab
{
    public function __construct(
        private CacheManager $cacheManager,
        private DropInManager $dropIns,
        private ObjectCacheCompatibility $objectCacheCompatibility,
    ) {
    }

    public function render(SettingsRenderer $renderer): void
    {
        $collector = new MetricsCollector($this->cacheManager, $renderer->settings);
        $stats = $collector->getStats(includeMonitoring: false);
        $object = $stats["redis"];
        $html = $stats["html"];
        ?>
        <section class="wpsc-section">
            <div class="wpsc-section-header">
                <h3 class="wpsc-section-title">Performance Overview</h3>
                <p class="wpsc-section-desc">Cache and server statistics. Refresh to check the latest values.</p>
            </div>
            <div class="wpsc-section-body">
                <div class="wpsc-stats-grid">
                    <div class="wpsc-stat-card">
                        <div>
                            <div class="wpsc-stat-header"><span class="dashicons dashicons-database"></span> <?php echo esc_html(!empty($object['enabled']) ? $object['backend'] . ' Object Cache' : 'Object Cache'); ?>
                            </div>
                            <?php if (!empty($object["enabled"])): ?>
                                <?php if (!empty($object["connected"])): ?>
                                    <div class="wpsc-stat-big-number">
                                        <?php echo esc_html($object["hit_ratio"]); ?>%
                                    </div>
                                    <div class="wpsc-stat-label">Hit Ratio</div>
                                <?php else: ?>
                                    <div class="wpsc-status-pill error" title="<?php echo esc_attr($object['error'] ?? 'Connection Failed'); ?>">Connection Failed</div>
                                    <?php if (!empty($object['error'])): ?>
                                        <div class="wpsc-stat-error">
                                            <?php echo esc_html($object['error']); ?>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php else: ?>
                                <div class="wpsc-status-pill warning">Disabled</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="wpsc-stat-card">
                        <div>
                            <div class="wpsc-stat-header"><span class="dashicons dashicons-html"></span> Page Cache</div>
                            <?php if ($html["enabled"]): ?>
                                <div class="wpsc-stat-big-number">
                                    <?php echo esc_html($html["files"]); ?>
                                </div>
                                <div class="wpsc-stat-label">Cached Pages</div>
                                <?php if (!empty($html['traffic'])): ?>
                                    <div class="wpsc-stat-traffic"><?php echo esc_html((string) $html['traffic']['hit_ratio']); ?>% hit ratio · <?php echo esc_html((string) $html['traffic']['hits']); ?> hits</div>
                                <?php endif; ?>
                            <?php else: ?>
                                <div class="wpsc-status-pill warning">Disabled</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="wpsc-stat-card">
                        <div class="wpsc-stat-header"><span class="dashicons dashicons-desktop"></span> Server</div>
                        <div class="wpsc-server-info">
                            <div>PHP: <strong>
                                    <?php echo esc_html($stats["system"]["php_version"]); ?>
                                </strong></div>
                            <div>Server: <strong>
                                    <?php echo esc_html($stats["system"]["server"]); ?>
                                </strong></div>
                        </div>
                    </div>
                </div>
                <div class="wpsc-refresh-actions">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="wpsc-form">
                        <?php wp_nonce_field("wpsc_refresh_stats"); ?>
                        <input type="hidden" name="action" value="wpsc_refresh_stats">
                        <button type="submit" class="wpsc-btn-secondary" data-loading-text="Refreshing...">
                            <span class="dashicons dashicons-update"></span> Refresh Data
                        </button>
                    </form>
                </div>
            </div>
        </section>

        <?php

        $renderer->renderCard(
            "Cache Preloader",
            "Automatically generate cache files.",
            static function (): void {
                ?>
            <div id="wpsc-preload-progress" class="wpsc-progress-container" hidden>
                <div class="wpsc-progress-header">
                    <span id="wpsc-preload-status" role="status" aria-live="polite">Initializing...</span>
                    <span id="wpsc-preload-percent">0%</span>
                </div>
                <progress id="wpsc-preload-bar" aria-labelledby="wpsc-preload-status" value="0" max="100"></progress>
            </div>
            <div class="wpsc-preload-actions">
                <button type="button" id="wpsc-start-preload" class="wpsc-btn-primary" aria-controls="wpsc-preload-progress">
                    <span class="dashicons dashicons-controls-play"></span> Start Preloading
                </button>
            </div>
            <?php
            },
            "dashicons-update",
        );

        $this->renderObjectCache($renderer);
    }

    private function renderObjectCache(SettingsRenderer $renderer): void
    {
        $objectCacheFile = WP_CONTENT_DIR . '/object-cache.php';
        $objectCacheInstalled = is_file($objectCacheFile);
        $installedBackend = $this->dropIns->installedObjectCacheBackend();
        $objectCacheOwned = $installedBackend !== null;
        $objectCacheCheck = $this->objectCacheCompatibility->inspect($renderer->settings, true);
        $configuredBackend = $objectCacheCheck->backend;
        $backendMatches = $objectCacheOwned && $configuredBackend !== null && $installedBackend === $configuredBackend;
        $renderer->renderCard(
            "Object Cache Drop-in",
            "Installed only after the selected persistent backend passes a live environment and connection check.",
            static function () use ($objectCacheInstalled, $objectCacheOwned, $installedBackend, $objectCacheCheck, $configuredBackend, $backendMatches): void {
                ?>
            <div class="wpsc-tool-status-box">
                <div>
                    <div class="wpsc-inline-tool">
                        <strong>Status:</strong>
                        <?php if ($backendMatches): ?>
                            <span class="wpsc-status-pill success"><span class="dashicons dashicons-yes"></span> <?php echo esc_html(ucfirst((string) $installedBackend)); ?> installed</span>
                        <?php elseif ($objectCacheInstalled && !$objectCacheOwned): ?>
                            <span class="wpsc-status-pill warning"><span class="dashicons dashicons-lock"></span> Managed by another plugin</span>
                        <?php elseif ($objectCacheOwned): ?>
                            <span class="wpsc-status-pill warning"><span class="dashicons dashicons-update"></span> <?php echo esc_html(ucfirst((string) $installedBackend)); ?> needs reconfiguration</span>
                        <?php elseif (!$objectCacheCheck->compatible()): ?>
                            <span class="wpsc-status-pill error"><span class="dashicons dashicons-warning"></span> Unavailable</span>
                        <?php else: ?>
                            <span class="wpsc-status-pill warning"><span class="dashicons dashicons-warning"></span> Ready to install <?php echo esc_html(ucfirst((string) $configuredBackend)); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!$objectCacheCheck->compatible()): ?>
                        <p class="description"><?php echo esc_html($objectCacheCheck->message()); ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <?php if ($objectCacheOwned): ?>
                        <a href="<?php echo esc_url(
                            wp_nonce_url(
                                admin_url(
                                    "admin-post.php?action=wpsc_remove_object_cache",
                                ),
                                "wpsc_remove_object_cache",
                            ),
                        ); ?>" class="wpsc-btn-ghost-danger wpsc-confirm-trigger"
                            data-confirm="Disable Object Cache?">Uninstall</a>
                    <?php endif; ?>
                    <?php if ($objectCacheCheck->compatible() && !$backendMatches): ?>
                        <a href="<?php echo esc_url(
                            wp_nonce_url(
                                admin_url(
                                    "admin-post.php?action=wpsc_install_object_cache",
                                ),
                                "wpsc_install_object_cache",
                            ),
                        ); ?>" class="wpsc-btn-primary"><?php echo $objectCacheOwned ? 'Install verified ' . esc_html(ucfirst((string) $configuredBackend)) : 'Install verified drop-in'; ?></a>
                    <?php elseif (!$objectCacheInstalled): ?>
                        <button type="button" class="wpsc-btn-primary" disabled aria-disabled="true">Install unavailable</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            },
            "dashicons-database-view",
        );
    }
}
