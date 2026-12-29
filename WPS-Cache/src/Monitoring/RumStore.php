<?php

declare(strict_types=1);

namespace WPSCache\Monitoring;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

final readonly class RumStore
{
    public function __construct(private Settings $settings)
    {
    }

    /** @param array<string, mixed> $payload */
    public function record(array $payload): bool
    {
        $now = time();
        $url = $payload['url'] ?? '/';
        if (!is_string($url) || strlen($url) > 2048) {
            return false;
        }
        $page = parse_url($url, PHP_URL_PATH);
        // Keep percent-encoded paths intact so MediaOptimizer can match REQUEST_URI.
        if (!is_string($page) || !str_starts_with($page, '/') || preg_match('/[<>\x00-\x20]/', $page)) {
            return false;
        }
        $page = substr($page, 0, 255);
        $entry = ['time' => $now, 'url' => $page];
        foreach (['lcp', 'cls', 'inp', 'ttfb'] as $metric) {
            if (!is_numeric($payload[$metric] ?? null)) {
                continue;
            }
            $value = (float) $payload[$metric];
            if (is_finite($value) && ($value > 0 || ($value === 0.0 && $metric === 'cls'))) {
                $entry[$metric] = min($metric === 'cls' ? 10.0 : 120000.0, $value);
            }
        }
        if (count($entry) === 2) {
            return false;
        }

        $origin = new SameOriginUrlGuard(home_url('/'));
        $lcp = $this->imagePath($payload['lcp_url'] ?? null, $origin);
        if ($lcp !== null) {
            $entry['lcp_url'] = $lcp;
            $this->remember('wpsc_lcp_images', $page, ['image' => $lcp, 'updated' => $now]);
        }
        $images = [];
        foreach (array_slice((array) ($payload['above_fold'] ?? []), 0, 20) as $url) {
            $path = $this->imagePath($url, $origin);
            if ($path !== null) {
                $images[$path] = true;
            }
        }
        if ($images !== []) {
            $this->remember('wpsc_above_fold_images', $page, ['images' => array_keys($images), 'updated' => $now]);
        }

        $entries = get_option('wpsc_rum_metrics', []);
        $entries = is_array($entries) ? array_values($entries) : [];
        $cutoff = $now - max(1, $this->settings->integer('metrics_retention')) * DAY_IN_SECONDS;
        // Samples are appended in time order. Only visit the expired prefix.
        $first = max(0, count($entries) - 9999);
        while ($first < count($entries) && (int) ($entries[$first]['time'] ?? 0) < $cutoff) {
            ++$first;
        }
        if ($first > 0) {
            $entries = array_slice($entries, $first);
        }
        $entries[] = $entry;
        return update_option('wpsc_rum_metrics', $entries, false);
    }

    private function imagePath(mixed $url, SameOriginUrlGuard $origin): ?string
    {
        if (!is_string($url) || $url === '' || strlen($url) > 2048 || !$origin->allows($url)) {
            return null;
        }
        $path = parse_url(esc_url_raw($url), PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : null;
    }

    /** @param array<string, mixed> $profile */
    private function remember(string $key, string $page, array $profile): void
    {
        $map = get_option($key, []);
        $map = is_array($map) ? $map : [];
        $previous = $map[$page] ?? null;
        // Avoid rewriting both hint maps on every visit to a popular page.
        if (is_array($previous) && (int) ($previous['updated'] ?? 0) > time() - HOUR_IN_SECONDS) {
            unset($previous['updated']);
            if ($previous === array_diff_key($profile, ['updated' => true])) {
                return;
            }
        }
        unset($map[$page]);
        $map[$page] = $profile;
        update_option($key, count($map) > 1000 ? array_slice($map, -1000, null, true) : $map, false);
    }
}
