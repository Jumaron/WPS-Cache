<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

final readonly class PreloadUrlProvider
{
    private const int MAX_SITEMAPS = 250;
    private const int QUERY_SIZE = 250;
    private const int DISCOVERY_SECONDS = 10;

    public function __construct(private Settings $settings, private SameOriginUrlGuard $guard)
    {
    }

    public function client(): PreloadClient
    {
        return new PreloadClient($this->settings, $this->guard);
    }

    /** @return list<string> */
    public function discover(int $limit = 10000): array
    {
        $home = home_url('/');
        if ($limit < 1 || !$this->settings->enabled('html_cache') || !$this->guard->allows($home)) {
            return [];
        }
        $deadline = hrtime(true) + self::DISCOVERY_SECONDS * 1_000_000_000;
        $client = $this->client();
        $urls = $client->canWarm($home) ? [$home => true] : [];
        $initial = count($urls);
        $source = $this->settings->string('preload_source');
        if ($limit > $initial && ($source === 'sitemap' || $source === 'both')) {
            $root = get_sitemap_url('index') ?: home_url('/wp-sitemap.xml');
            foreach ($this->fromSitemap($root, $deadline, $client) as $url) {
                $urls[$url] = true;
                if (count($urls) >= $limit) {
                    return array_keys($urls);
                }
            }
        }

        if (count($urls) >= $limit || ($source === 'sitemap' && count($urls) > $initial)) {
            return array_keys($urls);
        }

        // An ID-only query followed by get_permalink() loads each uncached post
        // separately. Pass the objects in pages and skip unrelated metadata.
        $size = min(self::QUERY_SIZE, $limit);
        $page = 1;
        $usesCategories = str_contains((string) get_option('permalink_structure', ''), '%category%');
        do {
            $query = new \WP_Query([
                'post_type' => 'any',
                'post_status' => 'publish',
                'has_password' => false,
                'posts_per_page' => $size,
                'paged' => $page++,
                'ignore_sticky_posts' => true,
                'cache_results' => false,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => $usesCategories,
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
            ]);
            foreach ($query->posts as $post) {
                $url = get_permalink($post);
                if (is_string($url) && $client->canWarm($url)) {
                    $urls[$url] = true;
                    if (count($urls) >= $limit) {
                        break 2;
                    }
                }
            }
        } while (count($query->posts) === $size && hrtime(true) < $deadline);
        return array_keys($urls);
    }

    /** @return \Generator<int, string> */
    private function fromSitemap(string $root, int|float $deadline, PreloadClient $client): \Generator
    {
        if (!$this->guard->allows($root)) {
            return;
        }

        // Traverse by index. Mark queued maps immediately to bound cycles and fan-out.
        $queue = [$root];
        $seen = [$root => true];
        $skipAuthors = $this->settings->enabled('bloat_disable_user_enumeration');
        for ($i = 0; isset($queue[$i]) && hrtime(true) < $deadline; ++$i) {
            $response = wp_safe_remote_get($queue[$i], [
                'timeout' => max(1, min(5, (int) ceil(($deadline - hrtime(true)) / 1_000_000_000))),
                'redirection' => 0,
                'limit_response_size' => 5 * 1024 * 1024,
            ]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }

            $body = wp_remote_retrieve_body($response);
            // Match page/map locations only, excluding nested image:loc entries.
            $index = preg_match('~<sitemapindex\b~i', $body) === 1;
            $offset = 0;
            while (preg_match('~<loc>\s*(?:<!\[CDATA\[([^<]*?)\]\]>|([^<]+?))\s*</loc>~i', $body, $match, PREG_OFFSET_CAPTURE, $offset)) {
                $offset = $match[0][1] + strlen($match[0][0]);
                $url = $match[1][1] !== -1 ? trim($match[1][0]) : html_entity_decode($match[2][0], ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (!($index ? $this->guard->allows($url) : $client->canWarm($url))) {
                    continue;
                }
                if (!$index) {
                    yield $url;
                } elseif ($skipAuthors && preg_match('~/wp-sitemap-users-\d+\.xml$|[?&]sitemap=users(?:&|$)~', $url)) {
                    // These archives redirect to the homepage, which is already queued.
                    continue;
                } elseif (!isset($seen[$url]) && count($queue) < self::MAX_SITEMAPS) {
                    $queue[] = $url;
                    $seen[$url] = true;
                }
            }
        }
    }
}
