<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

final readonly class PreloadUrlProvider
{
    private const int MAX_SITEMAPS = 250;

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
        if ($limit < 1 || !$this->guard->allows($home)) {
            return [];
        }
        $urls = [$home => true];
        $source = $this->settings->string('preload_source');
        if ($limit > 1 && ($source === 'sitemap' || $source === 'both')) {
            foreach ($this->fromSitemap(home_url('/wp-sitemap.xml')) as $url) {
                $urls[$url] = true;
                if (count($urls) >= $limit) {
                    return array_keys($urls);
                }
            }
        }

        if (count($urls) < $limit && ($source !== 'sitemap' || count($urls) === 1)) {
            $query = new \WP_Query([
                'post_type' => 'any',
                'post_status' => 'publish',
                'posts_per_page' => min(10000, $limit - count($urls)),
                'fields' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'no_found_rows' => true,
            ]);
            foreach ($query->posts as $id) {
                $url = get_permalink($id);
                if (is_string($url) && $this->guard->allows($url)) {
                    $urls[$url] = true;
                }
            }
        }
        return array_keys($urls);
    }

    /** @return \Generator<int, string> */
    private function fromSitemap(string $root): \Generator
    {
        if (!$this->guard->allows($root)) {
            return;
        }

        // Traverse by index. Mark queued maps immediately to bound cycles and fan-out.
        $queue = [$root];
        $seen = [$root => true];
        for ($i = 0; isset($queue[$i]); ++$i) {
            $response = wp_safe_remote_get($queue[$i], [
                'timeout' => 10,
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
            while (preg_match('~<loc>\s*([^<]+?)\s*</loc>~i', $body, $match, PREG_OFFSET_CAPTURE, $offset)) {
                $offset = $match[0][1] + strlen($match[0][0]);
                $url = html_entity_decode($match[1][0], ENT_QUOTES | ENT_XML1, 'UTF-8');
                if (!$this->guard->allows($url)) {
                    continue;
                }
                if (!$index) {
                    yield $url;
                } elseif (!isset($seen[$url]) && count($queue) < self::MAX_SITEMAPS) {
                    $queue[] = $url;
                    $seen[$url] = true;
                }
            }
        }
    }
}
