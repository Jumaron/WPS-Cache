<?php

declare(strict_types=1);

namespace WPSCache\Cache;

use LogicException;
use Throwable;
use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Registry and purge coordinator for cache-owning runtime modules. */
final class CacheManager
{
    /** @var array<string, Module&Purgeable> */
    private array $modules = [];

    /** @var array<string, string> */
    private array $errors = [];

    private bool $booted = false;

    public function register(Module&Purgeable $module): void
    {
        $id = $module->id();
        if (isset($this->modules[$id])) {
            throw new LogicException('Duplicate cache module: ' . $id);
        }

        $this->modules[$id] = $module;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;
        foreach ($this->modules as $id => $module) {
            try {
                $module->boot();
            } catch (Throwable $exception) {
                $this->errors[$id] = $exception->getMessage();
                error_log(sprintf(
                    '[WPS-Cache] Module %s failed to boot: %s',
                    $module::class,
                    $exception->getMessage(),
                ));
            }
        }
    }

    /** Backward-compatible hook callback. */
    public function initializeCache(): void
    {
        $this->boot();
    }

    public function clearContentCaches(): bool
    {
        return $this->purge(false);
    }

    public function clearAllCaches(): bool
    {
        return $this->purge(true);
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function get(string $id): ?Module
    {
        return $this->modules[$id] ?? null;
    }

    /** Backward-compatible alias used by dashboard metrics. */
    public function getDriver(string $id): ?Module
    {
        return $this->get($id);
    }

    public function clearHtmlCache(): bool
    {
        return $this->purgeOne('page', true);
    }

    public function clearRedisCache(): bool
    {
        return $this->purgeOne('redis');
    }

    public function clearVarnishCache(): bool
    {
        return $this->purgeOne('varnish');
    }

    public function clearUrl(string $url): bool
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $url = home_url($url);
        }
        if (!(new SameOriginUrlGuard(home_url('/')))->allows($url)) {
            return false;
        }

        $pageCache = $this->modules['page'] ?? null;
        $success = $pageCache instanceof PageCache ? $pageCache->purgeUrl($url) : false;
        do_action('wpsc_cache_url_cleared', $url, $success);
        return $success;
    }

    /** WordPress resolves get_permalink($id) against the new slug after an update. */
    public function clearPreviousPermalink(int $postId, \WP_Post $post, \WP_Post $previous): void
    {
        if ($previous->post_status !== 'publish' || $previous->post_type === 'revision') {
            return;
        }
        $old = get_permalink($previous);
        if ($old !== get_permalink($post)) {
            $this->clearUrl($old);
        }
    }

    public function clearPost(int $postId): bool
    {
        if ($postId <= 0 || !function_exists('get_permalink')) {
            return false;
        }
        $postType = (string) get_post_type($postId);
        // A revision is saved separately from its parent. Auto-drafts have no public URL.
        if ($postType === 'revision' || get_post_status($postId) === 'auto-draft') {
            return true;
        }

        $permalink = get_permalink($postId);
        $urls = array_filter([
            home_url('/'),
            get_post_type_archive_link($postType),
        ], 'is_string');
        foreach (get_object_taxonomies($postType) as $taxonomy) {
            $terms = get_the_terms($postId, $taxonomy);
            if (!is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                $link = get_term_link($term);
                if (is_string($link)) {
                    $urls[] = $link;
                }
            }
        }
        $success = !is_string($permalink) || $this->clearUrl($permalink);
        $page = $this->modules['page'] ?? null;
        foreach (array_unique($urls) as $url) {
            if ($url !== $permalink) {
                $success = $this->clearUrl($url) && $success;
            }
            if ($page instanceof PageCache) {
                $success = $page->purgePagination($url) && $success;
            }
        }
        $varnish = $this->modules['varnish'] ?? null;
        if ($varnish instanceof VarnishCache) {
            $varnish->purgePost($postId);
        }
        $rest = $this->modules['rest'] ?? null;
        if ($rest instanceof RestResponseCache) {
            $rest->purge();
        }
        return $success;
    }

    private function purge(bool $includeRuntimeCaches): bool
    {
        $this->errors = [];

        $backend = defined('WP_Object_Cache::WPSC_BACKEND') ? constant('WP_Object_Cache::WPSC_BACKEND') : null;
        foreach ($this->modules as $id => $_) {
            // The owned object-cache drop-in purges the same namespace below.
            if (!$includeRuntimeCaches || $backend !== $id) {
                $this->purgeOne($id);
            }
        }

        if ($includeRuntimeCaches) {
            try {
                if (!wp_cache_flush()) {
                    $this->errors['runtime_object_cache'] = 'Object cache flush failed.';
                }
            } catch (Throwable $exception) {
                $this->errors['runtime_object_cache'] = $exception->getMessage();
            }
            // REST entries are purged by their owner above. Other plugins' transients,
            // including network-wide entries, must survive a routine cache purge.
            delete_transient(MetricsCollector::CACHE_KEY);
            $this->invalidateDropInOpcache();
        }

        if (!isset($this->modules['page'])) {
            $this->clearHtmlCache();
        }
        $success = $this->errors === [];
        do_action('wpsc_cache_cleared', $success, array_values($this->errors));

        return $success;
    }

    private function purgeOne(string $id, bool $fallbackToFilesystem = false): bool
    {
        $module = $this->modules[$id] ?? null;
        if ($module === null && !$fallbackToFilesystem) {
            return false;
        }

        try {
            if ($module !== null) {
                $module->purge();
            } elseif (defined('WPSC_CACHE_DIR')) {
                CacheDirectory::removeTree(WPSC_CACHE_DIR . 'html/');
            }
            unset($this->errors[$id]);
            return true;
        } catch (Throwable $exception) {
            $this->errors[$id] = $exception->getMessage();
            return false;
        }
    }

    private function invalidateDropInOpcache(): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }

        @opcache_invalidate(WP_CONTENT_DIR . '/advanced-cache.php', true);
        @opcache_invalidate(WP_CONTENT_DIR . '/object-cache.php', true);
        @opcache_invalidate(ABSPATH . 'wp-config.php', true);
    }
}
