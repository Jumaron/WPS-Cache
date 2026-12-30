<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Config\SettingsRepository;
use WPSCache\Infrastructure\WordPress\DropInManager;

final readonly class CacheTab implements SettingsTab
{
    public function __construct(private DropInManager $dropIns)
    {
    }

    public function render(SettingsRenderer $renderer): void
    {
        $shared = SettingsRepository::canManageSharedFiles();
        $conflict = $shared ? $this->dropIns->objectCacheConflict() : null;
        $readOnly = isset($renderer->locks['html_cache']) && (!$shared || $conflict !== null);
        if (!$readOnly) {
            $renderer->formStart();
        }

        $renderer->renderCard(
            "Page caching",
            "Choose which pages to save and how often to refresh them.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "html_cache",
                    "Enable page cache",
                    "Serve saved HTML to eligible visitors so WordPress can skip rebuilding the page.",
                );
                $renderer->renderConditionalGroup(['html_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput(
                        "cache_lifetime",
                        "Cache lifespan (seconds)",
                        "Cached pages expire after this interval. The default is 3,600 seconds (1 hour).",
                        "number",
                        ["min" => "60", "max" => "31536000"],
                    );
                    $renderer->renderTextarea(
                        "excluded_urls",
                        "Never cache these URLs",
                        "Enter one path per line for account pages, carts and other personalized content.",
                        ["placeholder" => "/my-account/\n/contact/"],
                    );
                }, 'all', 'Page cache settings');
            },
            "cache",
        );

        $renderer->renderCard(
            "Preloading",
            "Build cached pages in advance. You can also start a manual run from the dashboard.",
            static function () use ($renderer): void {
                $renderer->renderRadioGroup(
                    "preload_interval",
                    "Automatic preload",
                    "Choose how often to refresh the cache automatically.",
                    [
                        "hourly" => "Hourly",
                        "daily" => "Daily",
                        "weekly" => "Weekly",
                        "disabled" => "Off",
                    ],
                );
                $renderer->renderRadioGroup('preload_source', 'Preload sources', 'The sitemap option checks nested WordPress sitemaps and falls back to the database.', ['sitemap' => 'Sitemap', 'both' => 'Sitemap + database', 'wordpress' => 'Database only']);
                $renderer->renderInput('preload_batch_size', 'Scheduled batch size', 'Each batch preloads up to this many URLs. Slow sites can resume in a later batch.', 'number', ['min' => 1, 'max' => 500]);
                $renderer->renderInput('preload_concurrency', 'Parallel requests', 'Maximum simultaneous dashboard requests. On LiteSpeed, WPS Cache runs one at a time to keep PHP workers available.', 'number', ['min' => 1, 'max' => 10]);
            },
            "clock",
        );

        if (!$shared) {
            if (!$readOnly) {
                $renderer->formEnd();
            }
            return;
        }
        if ($conflict !== null) {
            $renderer->renderCard(
                'Object cache',
                '',
                static fn() => SettingsRenderer::objectCacheLock($conflict),
                'database',
                'wpsc-object-cache',
            );
            if (!$readOnly) {
                $renderer->formEnd();
            }
            return;
        }
        $renderer->renderCard(
            "Object cache",
            "Choose one service to reuse database results across requests. Switching services turns off the other one.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "redis_cache",
                    "Enable Redis object cache",
                    "Connect to a Redis server using the settings below.",
                    ['data-exclusive' => 'wpsc_memcached_cache'],
                );
                $renderer->renderConditionalGroup(['redis_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("redis_host", "Host", "Use 127.0.0.1 for a local service or enter its private hostname.");
                    $renderer->renderInput("redis_port", "Port", "Redis commonly listens on 6379.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("redis_db", "Database", "Choose a Redis database number from 0 to 15.", "number", ["min" => "0", "max" => "15"]);
                    $renderer->renderInput("redis_password", "Password", "Optional. Leave blank to keep the saved password.", "password");
                    $renderer->renderInput("redis_prefix", "Key prefix", "Separates this site's keys from other applications.");
                    $renderer->renderToggle("redis_tls", "Use TLS", "Encrypt traffic between WordPress and Redis.");
                }, 'all', 'Redis connection settings');
                $renderer->renderToggle(
                    "memcached_cache",
                    "Enable Memcached object cache",
                    "Requires the PHP Memcached extension and a reachable Memcached server.",
                    ['data-exclusive' => 'wpsc_redis_cache'],
                );
                $renderer->renderConditionalGroup(['memcached_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("memcached_host", "Host", "Use 127.0.0.1 for a local service or enter its private hostname.");
                    $renderer->renderInput("memcached_port", "Port", "Memcached commonly listens on 11211.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("memcached_prefix", "Key prefix", "Separates this site's keys from other applications.");
                    $renderer->renderInput("memcached_persistent_id", "Persistent connection ID", "Use the same ID to reuse a connection across requests.");
                }, 'all', 'Memcached connection settings');
            },
            "database",
            "wpsc-object-cache",
        );

        $renderer->formEnd();
    }
}
