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
    public function record(array $payload): void
    {
        $now = time();
        $path = is_string($payload['url'] ?? null) ? parse_url($payload['url'], PHP_URL_PATH) : '/';
        $page = substr('/' . ltrim(sanitize_text_field((string) $path), '/'), 0, 255);
        $entry = ['time' => $now, 'url' => $page];
        foreach (['lcp', 'cls', 'inp', 'ttfb'] as $metric) {
            $value = is_numeric($payload[$metric] ?? null) ? (float) $payload[$metric] : 0.0;
            $entry[$metric] = max(0.0, min($metric === 'cls' ? 10.0 : 120000.0, $value));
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
        $cutoff = $now - max(1, $this->settings->integer('metrics_retention')) * DAY_IN_SECONDS;
        $retained = [];
        if (is_array($entries)) {
            foreach ($entries as $item) {
                if (is_array($item) && (int) ($item['time'] ?? 0) >= $cutoff) {
                    $retained[] = $item;
                }
            }
        }
        $retained[] = $entry;
        update_option('wpsc_rum_metrics', count($retained) > 10000 ? array_slice($retained, -10000) : $retained, false);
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
        unset($map[$page]);
        $map[$page] = $profile;
        update_option($key, count($map) > 1000 ? array_slice($map, -1000, null, true) : $map, false);
    }
}
