<?php

declare(strict_types=1);

namespace WPSCache\Cache\ReverseProxy;

use WPSCache\Cache\ResponsePolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Integration\WooCommerce\CacheBypass;

/** Varnish tag emission and invalidation for posts and archives. */
final readonly class VarnishCache implements Module, Purgeable
{
    private PurgeEndpoint $endpoint;
    private int $ttl;
    private Settings $settings;

    public function __construct(
        Settings|array $settings,
        string $host = '127.0.0.1',
        int $port = 6081,
        int $defaultTtl = 604800,
    ) {
        $this->endpoint = new PurgeEndpoint($host, $port);
        $this->ttl = max(0, $defaultTtl);
        $this->settings = $settings instanceof Settings ? $settings : new Settings($settings);
    }

    public function id(): string
    {
        return 'varnish';
    }

    public function boot(): void
    {
        add_action('wpsc_cache_url_cleared', [$this, 'purgeUrl'], 10, 1);
        if (!is_admin()) {
            add_action('template_redirect', [$this, 'addCacheHeaders'], PHP_INT_MAX);
        }
    }

    public function addCacheHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        if ($this->shouldBypass()) {
            header('X-Do-Not-Cache: true');
            return;
        }

        $tags = ['global'];
        if (is_singular()) {
            $id = (int) get_queried_object_id();
            $tags[] = 'post-' . $id;
            array_push($tags, ...$this->categoryTags($id));
        } elseif (is_archive() || is_home()) {
            $tags[] = 'archive';
            if (is_category() || is_tag() || is_tax()) {
                $tags[] = 'term-' . get_queried_object_id();
            }
        }

        // Only the completed page writer can decide on a public lifetime.
        header('X-Cache-Tags: ' . implode(',', array_unique($tags)), false);
    }

    private function shouldBypass(): bool
    {
        if (
            is_user_logged_in() || is_feed() || is_trackback() ||
            !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) ||
            (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || ResponsePolicy::hasCredentials() ||
            isset($_SERVER['HTTP_RANGE']) || (new CacheBypass($this->settings))->shouldBypass()
        ) {
            return true;
        }

        $cookie = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
        foreach ($this->settings->bypassCookies(true) as $fragment) {
            if ($fragment !== '' && str_contains($cookie, $fragment)) {
                return true;
            }
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if (str_contains($uri, '?')) {
            return true;
        }
        foreach ($this->settings->strings('excluded_urls') as $path) {
            if ($path !== '' && str_contains($uri, $path)) {
                return true;
            }
        }
        foreach ($this->settings->strings('cache_bypass_user_agents') as $agent) {
            if ($agent !== '' && stripos((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $agent) !== false) {
                return true;
            }
        }
        foreach (headers_list() as $header) {
            if (!ResponsePolicy::supportsPageHeader($header, $this->ttl)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function categoryTags(int $postId): array
    {
        $tags = [];
        foreach (get_the_category($postId) as $category) {
            $tags[] = 'term-' . (int) $category->term_id;
        }
        return $tags;
    }

    public function purgePost(int $post_id): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        foreach (array_unique(['post-' . $post_id, 'archive', ...$this->categoryTags($post_id)]) as $tag) {
            $this->endpoint->send('/', ['X-Purge-Tags' => $tag]);
        }
    }

    /** Early page hits may have no WordPress tags. Purge the exact path too. */
    public function purgeUrl(string $url): void
    {
        $path = PurgeEndpoint::sitePath($url);
        if ($path !== null) {
            $this->endpoint->send($path);
        }
    }

    public function purgeAll(): void
    {
        $this->endpoint->send('/', ['X-Purge-Method' => 'regex', 'X-Purge-Tags' => '.*']);
    }

    public function purge(): void
    {
        $this->purgeAll();
    }
}
