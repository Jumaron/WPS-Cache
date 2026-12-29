<?php

declare(strict_types=1);

namespace WPSCache\Cache\ReverseProxy;

use WPSCache\Cache\ResponsePolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

/** Varnish tag emission and invalidation for posts and archives. */
final readonly class VarnishCache implements Module, Purgeable
{
    private string $endpoint;
    private int $ttl;
    private array $bypassCookies;

    public function __construct(
        Settings|array $settings,
        string $host = '127.0.0.1',
        int $port = 6081,
        int $defaultTtl = 604800,
    ) {
        $this->endpoint = sprintf('http://%s:%d/', $host, $port);
        $this->ttl = max(0, $defaultTtl);
        $this->bypassCookies = ($settings instanceof Settings ? $settings : new Settings($settings))->bypassCookies();
    }

    public function id(): string
    {
        return 'varnish';
    }

    public function boot(): void
    {
        if (!is_admin()) {
            add_action('send_headers', [$this, 'addCacheHeaders']);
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
            $id = (int) get_the_ID();
            $tags[] = 'post-' . $id;
            array_push($tags, ...$this->categoryTags($id));
        } elseif (is_archive() || is_home()) {
            $tags[] = 'archive';
            if (is_category() || is_tag() || is_tax()) {
                $tags[] = 'term-' . get_queried_object_id();
            }
        }

        header('X-Cache-Tags: ' . implode(',', $tags));
        header('Cache-Control: public, max-age=' . $this->ttl);
    }

    private function shouldBypass(): bool
    {
        if (
            is_user_logged_in() || is_feed() || is_trackback() ||
            !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) ||
            (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) || ResponsePolicy::hasCredentials()
        ) {
            return true;
        }

        $cookie = (string) ($_SERVER['HTTP_COOKIE'] ?? '');
        foreach ($this->bypassCookies as $fragment) {
            if ($fragment !== '' && str_contains($cookie, $fragment)) {
                return true;
            }
        }

        return ResponsePolicy::restrictedHeaders();
    }

    /** @return list<string> */
    private function categoryTags(int $postId): array
    {
        $tags = [];
        foreach (get_the_category($postId) as $category) {
            $tags[] = 'term-' . $category->term_id;
        }
        return $tags;
    }

    public function purgePost(int $post_id): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        foreach (['post-' . $post_id, 'archive', ...$this->categoryTags($post_id)] as $tag) {
            $this->sendPurgeRequest(['X-Purge-Tags' => $tag]);
        }
    }

    public function purgeAll(): void
    {
        $this->sendPurgeRequest(['X-Purge-Method' => 'regex', 'X-Purge-Tags' => '.*']);
    }

    public function purge(): void
    {
        $this->purgeAll();
    }

    /** @param array<string, string> $headers */
    private function sendPurgeRequest(array $headers): void
    {
        $site = parse_url(home_url('/'));
        $headers['Host'] = ($site['host'] ?? 'localhost') . (isset($site['port']) ? ':' . $site['port'] : '');
        $headers['User-Agent'] = 'WPS-Cache-Purger/1.0';

        $response = wp_remote_request($this->endpoint, [
            'method' => 'PURGE',
            'headers' => $headers,
            'blocking' => false,
            'redirection' => 0,
            'timeout' => 1,
        ]);
        if (is_wp_error($response)) {
            error_log('[WPS-Cache] Varnish purge failed: ' . $response->get_error_message());
        }
    }
}
