<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Admin\CacheActionController;
use WPSCache\Admin\Settings\Recommendations;
use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Admin\UI\Icon;
use WPSCache\Admin\UI\TabManager;
use WPSCache\Admin\UI\Theme;
use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Scheduling\PreloadClient;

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
        $settings = $renderer->settings;
        $collector = new MetricsCollector($this->cacheManager, $settings);
        $stats = $collector->getStats(includeMonitoring: false);
        $system = $stats['system'];
        $timestamp = (string) ($stats['timestamp'] ?? '');
        ?>
        <header class="wpsc-header">
            <h1>Dashboard</h1>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="wpsc-form wpsc-refresh">
                <?php wp_nonce_field('wpsc_refresh_stats'); ?>
                <input type="hidden" name="action" value="wpsc_refresh_stats">
                <?php if ($timestamp !== '' && $settings->enabled('enable_metrics')): ?>
                    <span title="<?php echo esc_attr($timestamp); ?>">Updated <?php echo esc_html(substr($timestamp, 11, 5)); ?></span>
                <?php endif; ?>
                <button type="submit" class="wpsc-btn-secondary" data-loading-text="Refreshing…">
                    <?php echo Icon::svg('refresh'); ?> Refresh
                </button>
            </form>
            <?php Theme::render(); ?>
        </header>
        <?php $this->overview($renderer, $stats['html']); ?>
        <?php $this->recommendations($renderer); ?>
        <div class="wpsc-dashboard-grid">
            <?php $this->performance($settings, $stats['html']['traffic'] ?? [], isset($renderer->locks['html_cache'])); ?>
            <?php $this->optimizations($renderer); ?>
            <?php $this->objectCache($settings, $stats['redis']); ?>
            <section class="wpsc-panel">
                <h2>Server details</h2>
                <dl class="wpsc-facts">
                    <div><dt>Web server</dt><dd><?php echo esc_html($system['server']); ?></dd></div>
                    <div><dt>PHP version</dt><dd><?php echo esc_html($system['php_version']); ?></dd></div>
                    <div><dt>PHP memory limit</dt><dd><?php echo esc_html(($system['memory_limit'] ?? '') === '-1' ? 'Unlimited' : ($system['memory_limit'] ?? '—')); ?></dd></div>
                </dl>
                <a class="wpsc-link" href="<?php echo esc_url(TabManager::url('tools') . '#wpsc-diagnostics'); ?>">View diagnostics <?php echo Icon::svg('up-right'); ?></a>
            </section>
        </div>
        <?php
    }

    private function recommendations(SettingsRenderer $renderer): void
    {
        if (Recommendations::networkManaged()) {
            echo '<div class="wpsc-notice warning" role="status">Network settings are active. Recommendations cannot be applied to this site.</div>';
            return;
        }
        $plan = new Recommendations($renderer->settings, $renderer->locks);
        $on = $off = [];
        foreach ($plan->changes as $key => $target) {
            if ($target) {
                $on[] = Recommendations::TARGETS[$key][1];
            } else {
                $off[] = Recommendations::TARGETS[$key][1];
            }
        }
        ?>
        <section class="wpsc-panel wpsc-recommendations">
            <div>
                <h2>Recommended settings</h2>
                <?php if ($plan->changes): ?>
                    <p><?php echo esc_html(Recommendations::summary($plan->changes)); ?> All other settings stay as they are.</p>
                <?php else: ?>
                    <p>All available settings match the recommendations.</p>
                <?php endif; ?>
                <?php if ($plan->changes || $plan->skipped): ?>
                    <details>
                        <summary><?php echo $plan->changes ? 'Review changes' : 'View skipped settings'; ?>
                            <?php if ($plan->skipped): ?> · <?php echo array_sum(array_map('count', $plan->skipped)); ?> locked<?php endif; ?>
                        </summary>
                        <?php if ($on): ?><p><strong>Turn on</strong> <?php echo esc_html(implode(', ', $on)); ?></p><?php endif; ?>
                        <?php if ($off): ?><p><strong>Turn off</strong> <?php echo esc_html(implode(', ', $off)); ?></p><?php endif; ?>
                        <?php foreach ($plan->skipped as $provider => $labels): ?>
                            <p><strong>Skipped · <?php echo esc_html($provider); ?></strong> <?php echo esc_html(implode(', ', $labels)); ?></p>
                        <?php endforeach; ?>
                    </details>
                <?php endif; ?>
            </div>
            <?php if ($plan->changes): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="wpsc-form">
                    <?php SettingsRenderer::actionNonce('wpsc_apply_recommendations'); ?>
                    <input type="hidden" name="action" value="wpsc_apply_recommendations">
                    <button type="submit" class="wpsc-btn-primary" data-loading-text="Applying…">
                        <?php echo Icon::svg('check'); ?> Apply recommendations
                    </button>
                </form>
            <?php else: ?>
                <span class="wpsc-status-pill success">Up to date</span>
            <?php endif; ?>
        </section>
        <?php
    }

    private function overview(SettingsRenderer $renderer, array $html): void
    {
        $settings = $renderer->settings;
        $enabled = $settings->enabled('html_cache');
        $lock = $renderer->locks['html_cache'] ?? null;
        $metrics = $settings->enabled('enable_metrics');
        $files = (int) ($html['files'] ?? -1);
        ?>
        <section class="wpsc-overview">
            <h2>Page cache <?php
                if ($lock) {
                    SettingsRenderer::lockBadge();
                } else {
                    echo '<span class="wpsc-status-pill', $enabled ? ' success' : '', '">',
                        $enabled ? 'Enabled' : 'Disabled', '</span>';
                }
            ?></h2>
            <?php if ($enabled && $metrics): ?>
                <dl class="wpsc-totals">
                    <div><dt>Cached pages</dt><dd><?php echo $files < 0 ? '—' : esc_html(number_format_i18n($files)); ?></dd></div>
                    <div><dt>Cache size</dt><dd><?php echo $files < 0 ? '—' : esc_html($html['size']); ?></dd></div>
                    <div><dt>Data served</dt><dd><?php echo esc_html(size_format((int) ($html['traffic']['bytes_served'] ?? 0))); ?></dd></div>
                </dl>
                <?php if ($files < 0): ?><p>Refresh to recount cached pages.</p><?php endif; ?>
            <?php elseif ($enabled): ?>
                <p>Enable dashboard metrics to track cached pages, disk space and traffic.</p>
            <?php elseif ($lock): ?>
                <p><strong><?php echo esc_html($lock[1]); ?> detected.</strong> Page caching and preloading are paused in WPS Cache.</p>
            <?php else: ?>
                <p>Enable page caching to serve saved HTML to visitors.</p>
            <?php endif; ?>
            <div class="wpsc-inline-tool">
                <?php if ($enabled): ?>
                    <button type="button" id="wpsc-start-preload" class="wpsc-btn-primary" aria-controls="wpsc-preload-progress"
                        data-batch="<?php echo CacheActionController::PRELOAD_BATCH; ?>"
                        data-concurrency="<?php echo esc_attr((string) (PreloadClient::isLiteSpeed() ? 1 : $settings->integer('preload_concurrency'))); ?>">
                        <?php echo Icon::svg('bolt'); ?> Preload cache
                    </button>
                <?php elseif (!$lock): ?>
                    <a class="wpsc-btn-primary" href="<?php echo esc_url(TabManager::url('cache')); ?>">Set up page cache <?php echo Icon::svg('next'); ?></a>
                <?php endif; ?>
                <?php $renderer->purgeButton(); ?>
            </div>
            <div id="wpsc-preload-progress" class="wpsc-progress-container" hidden>
                <div class="wpsc-progress-header">
                    <span id="wpsc-preload-status" role="status"></span>
                    <span id="wpsc-preload-percent">0%</span>
                </div>
                <progress id="wpsc-preload-bar" aria-labelledby="wpsc-preload-status" value="0" max="100"></progress>
                <button type="button" class="wpsc-btn-secondary" id="wpsc-stop-preload" hidden>Stop preload</button>
                <details id="wpsc-preload-errors" hidden>
                    <summary>View failed requests</summary>
                    <ul></ul>
                </details>
            </div>
        </section>
        <?php
    }

    private function performance(Settings $settings, array $traffic, bool $locked): void
    {
        $hits = (int) ($traffic['hits'] ?? 0);
        $misses = (int) ($traffic['misses'] ?? 0);
        $total = $hits + $misses;
        $rate = $total > 0 ? round($hits * 100 / $total, 1) : 0;
        $interval = $locked ? 'Paused' : match ($settings->string('preload_interval')) {
            'daily' => 'Daily', 'hourly' => 'Hourly', 'weekly' => 'Weekly', default => 'Off',
        };
        $enabled = $settings->enabled('html_cache');
        $metrics = $settings->enabled('enable_metrics');
        ?>
        <section class="wpsc-panel wpsc-performance">
            <h2>Cache performance</h2>
            <div class="wpsc-chart">
                <div class="wpsc-ring">
                    <svg viewBox="0 0 120 120" aria-hidden="true">
                        <circle cx="60" cy="60" r="52" stroke="var(--track)"/>
                        <circle cx="60" cy="60" r="52" pathLength="100" stroke="var(--accent)"
                            stroke-dasharray="<?php echo esc_attr((string) $rate); ?> 100" transform="rotate(-90 60 60)"/>
                    </svg>
                    <strong><?php echo $total ? esc_html(number_format_i18n($rate, $rate == (int) $rate ? 0 : 1)) . '%' : '—'; ?></strong>
                    Hit rate
                </div>
                <?php if (!$enabled || !$metrics || !$total): ?>
                    <div>
                        <?php if (!$enabled): ?>
                            <p><?php echo $locked ? 'WPS Cache page statistics are paused.' : 'Page caching is off. Enable it to see cache hits and misses.'; ?></p>
                        <?php elseif (!$metrics): ?>
                            <a class="wpsc-link" href="<?php echo esc_url(TabManager::url('monitoring') . '#wpsc_enable_metrics'); ?>">Enable metrics <?php echo Icon::svg('next'); ?></a>
                        <?php else: ?>
                            <strong>No requests yet</strong>
                            <p>The hit rate will appear after the first page requests.</p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <dl class="wpsc-facts">
                        <div><dt class="wpsc-hits">Cache hits</dt><dd><?php echo esc_html(number_format_i18n($hits)); ?></dd></div>
                        <div><dt class="wpsc-misses">Cache misses</dt><dd><?php echo esc_html(number_format_i18n($misses)); ?></dd></div>
                        <div><dt>Total requests</dt><dd><?php echo esc_html(number_format_i18n($total)); ?></dd></div>
                    </dl>
                <?php endif; ?>
            </div>
            <a class="wpsc-schedule" href="<?php echo esc_url(TabManager::url('cache') . ($locked ? '' : '#wpsc_label_preload_interval')); ?>">
                <?php echo Icon::svg('clock'); ?> Preload schedule <strong><?php echo esc_html($interval); ?></strong>
                <?php echo Icon::svg('next'); ?>
            </a>
        </section>
        <?php
    }

    private function optimizations(SettingsRenderer $renderer): void
    {
        $links = [
            'media_lazy_load' => ['Image lazy loading', 'media', 'images'],
            'css_minify' => ['CSS minification', 'css_js', 'css_js'],
            'js_defer' => ['Defer JavaScript', 'css_js', 'bolt'],
            'cdn_enable' => ['CDN rewriting', 'cdn', 'cdn'],
        ];
        ?>
        <section class="wpsc-panel wpsc-features">
            <h2>Optimizations</h2>
            <?php foreach ($links as $key => [$label, $tab, $icon]): ?>
                <?php $locked = isset($renderer->locks[$key]); $enabled = !$locked && $renderer->settings->enabled($key); ?>
                <a href="<?php echo esc_url(TabManager::url($tab) . ($locked ? '' : '#wpsc_' . $key)); ?>">
                    <span class="wpsc-feature-icon"><?php echo Icon::svg($icon); ?></span>
                    <span><?php echo esc_html($label); ?>
                        <?php if ($locked): ?><small><?php echo esc_html($renderer->locks[$key][1]); ?></small><?php endif; ?>
                    </span>
                    <?php if ($locked): ?>
                        <?php SettingsRenderer::lockBadge(); ?>
                    <?php else: ?>
                        <span class="wpsc-status-pill <?php echo $enabled ? 'success' : ''; ?>"><?php echo $enabled ? 'On' : 'Off'; ?></span>
                    <?php endif; ?>
                    <?php echo Icon::svg('next'); ?>
                </a>
            <?php endforeach; ?>
        </section>
        <?php
    }

    private function objectCache(Settings $settings, array $object): void
    {
        if (!SettingsRepository::canManageSharedFiles()) {
            echo '<section class="wpsc-panel wpsc-object"><h2>Object cache</h2><p>Network administrators manage this connection from the main site.</p></section>';
            return;
        }
        $conflict = $this->dropIns->objectCacheConflict();
        if ($conflict !== null) {
            echo '<section class="wpsc-panel wpsc-object"><h2>Object cache</h2>';
            SettingsRenderer::objectCacheLock($conflict);
            echo '</section>';
            return;
        }
        $installed = $this->dropIns->installedObjectCacheBackend();
        // Installation performs the live connection check before writing anything.
        $check = $this->objectCacheCompatibility->inspect($settings, false);
        $matches = $installed !== null && $installed === $check->backend;
        $configured = $check->backend !== null;
        $failed = !empty($object['enabled']) && empty($object['connected']);
        $request = $matches ? ($object['request'] ?? null) : null;
        $label = match (true) {
            $failed => 'Connection failed',
            $matches => ucfirst($installed) . ' installed',
            $installed !== null => ucfirst($installed) . ' needs review',
            $configured => 'Not installed',
            default => 'Off',
        };
        ?>
        <section class="wpsc-panel wpsc-object">
            <h2>Object cache <span class="wpsc-status-pill <?php echo $failed ? 'error' : ($matches ? 'success' : ''); ?>"><?php echo esc_html($label); ?></span></h2>
            <?php if ($failed): ?>
                <p class="is-error"><?php echo esc_html($object['error'] ?? 'Could not reach the object cache.'); ?></p>
            <?php elseif ($matches && !empty($object['connected'])): ?>
                <?php if ($request && $request['hits'] + $request['misses'] > 0): ?>
                    <dl class="wpsc-object-stats">
                        <div><dt>Hit rate for this page load</dt><dd><?php echo esc_html(number_format_i18n($request['hit_ratio'], 2)); ?>%</dd></div>
                        <div><dt><?php echo esc_html($object['backend']); ?> hits</dt><dd><?php echo esc_html(number_format_i18n($request['persistent_hits'])); ?></dd></div>
                        <div><dt>In-memory hits</dt><dd><?php echo esc_html(number_format_i18n($request['hits'] - $request['persistent_hits'])); ?></dd></div>
                        <div><dt>Misses</dt><dd><?php echo esc_html(number_format_i18n($request['misses'])); ?></dd></div>
                    </dl>
                <?php endif; ?>
                <?php if (($object['hits'] ?? 0) + ($object['misses'] ?? 0) > 0): ?>
                    <p class="wpsc-server-rate">Server-wide hit rate &middot; <?php echo esc_html(number_format_i18n($object['hit_ratio'], 2)); ?>% across all clients</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (!$configured && $installed === null): ?>
                <p>Connect Redis or Memcached to reuse database results across page requests.</p>
            <?php elseif (!$check->compatible()): ?>
                <p><?php echo esc_html($check->message()); ?></p>
            <?php elseif (!$matches): ?>
                <p>WPS Cache will test the <?php echo esc_html(ucfirst((string) $check->backend)); ?> connection before installing the drop-in.</p>
            <?php endif; ?>
            <div class="wpsc-inline-tool">
                <?php if ($check->compatible() && !$matches): ?>
                    <a class="wpsc-btn-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wpsc_install_object_cache'), 'wpsc_install_object_cache')); ?>">Check &amp; install</a>
                <?php endif; ?>
                <?php if ($installed !== null): ?>
                    <a class="wpsc-btn-ghost-danger wpsc-confirm-trigger" data-confirm="Remove the object cache drop-in and flush the object cache?" data-loading-text="Removing…"
                       href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wpsc_remove_object_cache'), 'wpsc_remove_object_cache')); ?>">Uninstall</a>
                <?php endif; ?>
                <a class="wpsc-link" href="<?php echo esc_url(TabManager::url('cache') . ($check->backend === 'memcached' ? '#wpsc_memcached_cache' : '#wpsc_redis_cache')); ?>">
                    <?php echo $configured ? 'Connection settings' : 'Configure object cache'; ?> <?php echo Icon::svg('up-right'); ?>
                </a>
            </div>
        </section>
        <?php
    }
}
