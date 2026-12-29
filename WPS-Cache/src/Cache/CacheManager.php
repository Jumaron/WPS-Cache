<?php

declare(strict_types=1);

namespace WPSCache\Cache;

use LogicException;
use Throwable;
use WPSCache\Admin\Analytics\MetricsCollector;
use WPSCache\Cache\Page\PageCache;
use WPSCache\Cache\Rest\RestResponseCache;
use WPSCache\Cache\ReverseProxy\VarnishCache;
use WPSCache\Config\SettingsRepository;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Infrastructure\WordPress\DropInManager;

/** Registry and purge coordinator for cache-owning runtime modules. */
final class CacheManager
{
    /** @var array<string, Module&Purgeable> */
    private array $modules = [];

    /** @var array<string, string> */
    private array $errors = [];

    private bool $booted = false;

    /** @var array<string, string> Published permalink before WordPress changes the post or its terms. */
    private array $previousLinks = [];

    /** @var array<string, array{link: string|false, terms: array<int, \WP_Term>}> */
    private array $termChanges = [];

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

    private function postKey(int $postId): string
    {
        return get_current_blog_id() . ':' . $postId;
    }

    /** Even get_permalink($previous) resolves %category% from the current relationships. */
    public function rememberPermalink(int $postId): void
    {
        $post = get_post($postId);
        if ($post && $post->post_status === 'publish' && $post->post_type !== 'revision') {
            $link = get_permalink($post);
            if ($link) {
                $this->previousLinks[$this->postKey($postId)] = $link;
            }
        }
    }

    public function clearPreviousPermalink(int $postId, \WP_Post $post, \WP_Post $previous): void
    {
        $key = $this->postKey($postId);
        $old = $this->previousLinks[$key] ?? null;
        unset($this->previousLinks[$key]);
        if ($previous->post_status !== 'publish' || $previous->post_type === 'revision') {
            return;
        }
        $old ??= get_permalink($previous);
        if ($old && $old !== get_permalink($post)) {
            $this->clearUrl($old);
        }
    }

    /** Snapshot once per actual mutation, including appends and direct term removals. */
    public function rememberTerms(int $postId, mixed $termTaxonomyIds, string $taxonomy): void
    {
        $postKey = $this->postKey($postId);
        $key = $postKey . ':' . $taxonomy;
        if ($postId <= 0 || isset($this->termChanges[$key])) {
            return;
        }
        $post = get_post($postId);
        if (!$post || $post->post_status !== 'publish' || !is_object_in_taxonomy($post->post_type, $taxonomy)) {
            return;
        }
        $terms = get_the_terms($post, $taxonomy);
        $this->termChanges[$key] = [
            'link' => isset($this->previousLinks[$postKey]) ? false : get_permalink($post),
            'terms' => is_array($terms) ? array_column($terms, null, 'term_taxonomy_id') : [],
        ];
    }

    /**
     * Both hooks run after core clears the relationship cache. A replacement can
     * fire deleted_term_relationships followed by set_object_terms. Consume once.
     */
    public function termsChanged(int $postId, mixed $terms, array|string $idsOrTaxonomy, ?string $taxonomy = null): void
    {
        $taxonomy ??= is_string($idsOrTaxonomy) ? $idsOrTaxonomy : '';
        $postKey = $this->postKey($postId);
        $key = $postKey . ':' . $taxonomy;
        $before = $this->termChanges[$key] ?? null;
        if ($before === null) {
            return;
        }
        unset($this->termChanges[$key]);
        $current = get_the_terms($postId, $taxonomy);
        $after = is_array($current) ? array_column($current, null, 'term_taxonomy_id') : [];
        $archives = array_diff_key($before['terms'], $after);
        $added = array_diff_key($after, $before['terms']);
        if (!$archives && !$added) {
            return;
        }

        // A regular save already invalidates the current terms and post URL.
        // Direct taxonomy APIs can run after save_post or without it altogether.
        if (!isset($this->previousLinks[$postKey])) {
            $currentLink = get_permalink($postId);
            if ($before['link'] && $before['link'] !== $currentLink) {
                $this->clearUrl($before['link']);
            }
            if ($currentLink) {
                $this->clearUrl($currentLink);
            }
            $archives += $added;
            $rest = $this->modules['rest'] ?? null;
            if ($rest instanceof RestResponseCache) {
                $rest->purge();
            }
        }
        $page = $this->modules['page'] ?? null;
        foreach ($archives as $term) {
            $link = get_term_link($term);
            if (is_string($link)) {
                $this->clearUrl($link);
                if ($page instanceof PageCache) {
                    $page->purgePagination($link);
                }
            }
        }
    }

    /** A move to trash already invalidated the public URL on save_post. */
    public function beforeDeletePost(int $postId, \WP_Post $post): void
    {
        if ($post->post_status !== 'trash' && $post->post_status !== 'auto-draft' && $post->post_type !== 'revision') {
            $this->clearPost($postId);
        }
    }

    /** Includes approved comments inserted through REST, moderation and deletions. */
    public function commentCountChanged(int $postId, int $current, int $previous): void
    {
        if ($current !== $previous) {
            $this->clearPost($postId);
        }
    }

    /** Editing an already visible comment does not change the count. */
    public function commentEdited(int $commentId, array $data): void
    {
        if ((string) ($data['comment_approved'] ?? '') === '1') {
            $this->clearPost((int) ($data['comment_post_ID'] ?? 0));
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
        $page = $this->modules['page'] ?? null;
        if ($page instanceof PageCache && $page->cachesFeeds()) {
            $urls[] = get_feed_link();
            $urls[] = get_feed_link('comments_' . get_default_feed());
            $urls[] = get_post_comments_feed_link($postId);
        }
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

        // A plugin activation can change ownership after this request registered its drivers.
        $manageObjects = SettingsRepository::ownsSharedFiles()
            && ($includeRuntimeCaches || isset($this->modules['redis']) || isset($this->modules['memcached']))
            && (new DropInManager(WPSC_PLUGIN_DIR . 'includes', WP_CONTENT_DIR))->objectCacheConflict() === null;
        $backend = defined('WP_Object_Cache::WPSC_BACKEND') ? constant('WP_Object_Cache::WPSC_BACKEND') : null;
        foreach ($this->modules as $id => $_) {
            if (($id === 'redis' || $id === 'memcached') && !$manageObjects) {
                continue;
            }
            // The owned object-cache drop-in purges the same namespace below.
            if (!$includeRuntimeCaches || $backend !== $id) {
                $this->purgeOne($id);
            }
        }

        if ($includeRuntimeCaches) {
            try {
                // Third-party drop-ins can map flush() to the entire server.
                if ($manageObjects && ($backend !== null || !wp_using_ext_object_cache())
                    && !wp_cache_flush()) {
                    $this->errors['runtime_object_cache'] = 'Object cache flush failed.';
                }
            } catch (Throwable $exception) {
                $this->errors['runtime_object_cache'] = $exception->getMessage();
            }
            // REST entries are purged by their owner above. Other plugins' transients,
            // including network-wide entries, must survive a routine cache purge.
            delete_transient(MetricsCollector::CACHE_KEY);
            $this->invalidateDropInOpcache($manageObjects);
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
                (new PageCache([]))->purge();
            }
            unset($this->errors[$id]);
            return true;
        } catch (Throwable $exception) {
            $this->errors[$id] = $exception->getMessage();
            return false;
        }
    }

    private function invalidateDropInOpcache(bool $manageObjects): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }

        @opcache_invalidate(WP_CONTENT_DIR . '/advanced-cache.php', true);
        if ($manageObjects) {
            @opcache_invalidate(WP_CONTENT_DIR . '/object-cache.php', true);
        }
        @opcache_invalidate(ABSPATH . 'wp-config.php', true);
    }
}
