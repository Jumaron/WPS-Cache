<?php

declare(strict_types=1);

namespace WPSCache\Cli;

use WPSCache\Cache\CacheManager;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Optimization\Media\AttachmentBatch;
use WPSCache\Optimization\Media\ImageOptimizer;
use WPSCache\Scheduling\PreloadUrlProvider;

final readonly class Commands implements Module
{
    public function __construct(
        private CacheManager $cache,
        private PreloadUrlProvider $preload,
        private ImageOptimizer $images,
        private DatabaseOptimizer $database,
        private Settings $settings,
    ) {
    }

    public function id(): string
    {
        return 'cli';
    }

    public function boot(): void
    {
        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            // Register only user-facing commands. Passing this module also exposes boot() and id().
            foreach (['purge', 'preload', 'images', 'database', 'status'] as $name) {
                \WP_CLI::add_command('wps-cache ' . $name, $this->{$name}(...));
            }
        }
    }

    /**
     * Purge all caches or one same-origin page and all its variants.
     *
     * ## OPTIONS
     *
     * [--target=<url>]
     * : A page URL, distinct from the global WP-CLI site selector.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function purge(array $args, array $assoc): void
    {
        $target = $assoc['target'] ?? $assoc['url'] ?? self::legacyPurgeTarget($_SERVER['argv'] ?? []);
        $success = $target === null ? $this->cache->clearAllCaches() : $this->cache->clearUrl((string) $target);
        $success ? \WP_CLI::success('Cache purged.') : \WP_CLI::error('Cache purge failed.');
    }

    /**
     * WP-CLI consumes --url before dispatch. Preserve the old trailing form
     * without interpreting a global --url placed before the command as a page.
     *
     * @param list<string> $arguments
     */
    private static function legacyPurgeTarget(array $arguments): ?string
    {
        $index = array_search('wps-cache', $arguments, true);
        if ($index === false || ($arguments[$index + 1] ?? '') !== 'purge') {
            return null;
        }
        foreach (array_slice($arguments, $index + 2) as $argument) {
            if (str_starts_with($argument, '--url=')) {
                return substr($argument, 6);
            }
        }
        return null;
    }

    /**
     * Warm each configured device variant for public URLs.
     *
     * ## OPTIONS
     *
     * [--limit=<count>]
     * : Maximum number of URLs, including the home page.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function preload(array $args, array $assoc): void
    {
        $lock = \WPSCache\Config\FeatureConflicts::detect()['html_cache'] ?? null;
        if ($lock !== null) {
            \WP_CLI::error($lock);
        }
        $limit = max(1, min(100000, (int) ($assoc['limit'] ?? 10000)));
        $urls = $this->preload->discover($limit);
        $progress = \WP_CLI\Utils\make_progress_bar('Preloading', count($urls));
        $client = $this->preload->client();
        $warmed = $failed = 0;
        foreach ($urls as $url) {
            $statuses = $client->warm($url, 15);
            if ($statuses === []) {
                ++$failed;
            }
            foreach ($statuses as $status) {
                $status === 200 ? ++$warmed : ++$failed;
            }
            $progress->tick();
        }
        $progress->finish();
        if ($failed > 0) {
            \WP_CLI::error("$warmed variants warmed, $failed requests failed.");
        }
        \WP_CLI::success(sprintf('%d URLs, %d variants warmed.', count($urls), $warmed));
    }

    /**
     * Optimize or restore media.
     *
     * ## OPTIONS
     *
     * [--file=<path>]
     * : File or directory to process instead of the media library.
     *
     * [--restore]
     * : Restore originals from backups.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function images(array $args, array $assoc): void
    {
        $lock = \WPSCache\Config\FeatureConflicts::detect()['image_optimize_upload'] ?? null;
        if ($lock !== null) {
            \WP_CLI::error($lock);
        }
        $restore = !empty($assoc['restore']);
        $path = $assoc['file'] ?? $assoc['path'] ?? null;
        if ($path !== null && (!is_string($path) || $path === '' || !file_exists($path))) {
            \WP_CLI::error('Provide an existing file or directory with --file.');
        }
        $processed = $failed = 0;
        foreach ($this->imageFiles($path) as $attachmentId => $file) {
            $success = $restore
                ? $this->images->restore($file)
                : !empty($this->images->optimizeFile($file, $attachmentId)['success']);
            if ($success && $attachmentId > 0) {
                $this->images->refreshAttachment($attachmentId, $file);
            }
            $success ? ++$processed : ++$failed;
        }
        if ($failed > 0) {
            \WP_CLI::error("$processed images processed, $failed failed.");
        }
        \WP_CLI::success("$processed images processed.");
    }

    /** @return \Generator<int, string> */
    private function imageFiles(?string $path): \Generator
    {
        if ($path !== null) {
            if (!is_dir($path)) {
                yield 0 => $path;
                return;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                if ($entry->isFile() && !$entry->isLink()
                    && !preg_match('/\.(?:jpg|jpeg|png)\.(?:avif|webp|wps-lqip\.jpg)$/iD', $entry->getFilename())
                    && in_array(strtolower($entry->getExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'pdf'], true)) {
                    yield 0 => $entry->getPathname();
                }
            }
            return;
        }

        $after = 0;
        do {
            $ids = AttachmentBatch::after($after, 100, includePdf: false);
            if ($ids !== []) {
                update_meta_cache('post', $ids);
            }
            foreach ($ids as $id) {
                $after = $id;
                $file = get_attached_file($id);
                if (is_string($file)) {
                    yield $id => $file;
                }
            }
            if (count($ids) === 100 && wp_cache_supports('flush_runtime')) {
                wp_cache_flush_runtime();
            }
        } while (count($ids) === 100);
    }

    /**
     * Run selected database maintenance tasks.
     *
     * ## OPTIONS
     *
     * [<cleanup-key>...]
     * : One or more maintenance operations.
     *
     * [--all]
     * : Run all available maintenance operations.
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function database(array $args, array $assoc): void
    {
        $available = array_keys(DatabaseOptimizer::availableItems());
        $items = !empty($assoc['all']) ? $available : $args;
        if ($items === [] || array_diff($items, $available)) {
            \WP_CLI::error('Select --all or one or more of ' . implode(', ', $available) . '.');
        }
        $count = $this->database->processCleanup($items);
        \WP_CLI::success($count . ' database operations completed.');
    }

    public function status(): void
    {
        \WP_CLI::line(wp_json_encode([
            'version' => WPSC_VERSION,
            'page_cache' => $this->settings->enabled('html_cache'),
            'redis' => $this->settings->enabled('redis_cache'),
            'memcached' => $this->settings->enabled('memcached_cache'),
            'nginx' => $this->settings->enabled('nginx_cache'),
            'varnish' => $this->settings->enabled('varnish_cache'),
        ], JSON_PRETTY_PRINT) ?: '{}');
    }
}
