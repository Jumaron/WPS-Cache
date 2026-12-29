<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Optimization\Assets\StylesheetUrls;

/** Self-host explicitly approved standalone scripts and stylesheets. */
final readonly class ExternalAssetLocalizer implements HtmlProcessor
{
    private const int MAX_BYTES = 2097152;

    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        $approved = [];
        foreach ((array) ($this->settings['self_host_asset_urls'] ?? []) as $url) {
            if (!is_string($url) || !str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            $parts = parse_url($url);
            $extension = strtolower(pathinfo($parts['path'] ?? '', PATHINFO_EXTENSION));
            if (!isset($parts['user']) && !isset($parts['fragment']) && in_array($extension, ['css', 'js'], true)) {
                $approved[$url] = $extension;
            }
        }
        if (!$approved) {
            return $html;
        }
        $resolved = [];
        return HtmlDocument::rewrite($html, ['link' => true, 'script' => true], function (
            string $name, string $open, string $content, string $close,
        ) use ($approved, &$resolved): string {
            $ranges = [];
            $attrs = HtmlDocument::attributes($open, $ranges);
            $field = $name === 'link' ? 'href' : (isset($attrs['data-wpsc-src']) ? 'data-wpsc-src' : 'src');
            $url = $attrs[$field] ?? '';
            if (!isset($approved[$url]) || isset($attrs['integrity']) || isset($attrs['data-wpsc-keep'])) {
                return $open . $content . $close;
            }
            if ($name === 'link') {
                $rel = strtolower($attrs['rel'] ?? '');
                $type = strtolower($attrs['as'] ?? '');
                if (!(($rel === 'stylesheet' && $approved[$url] === 'css') ||
                    ($rel === 'preload' && $type === ($approved[$url] === 'css' ? 'style' : 'script')))) {
                    return $open;
                }
            } elseif ($approved[$url] !== 'js' || !in_array(strtolower($attrs['data-wpsc-type'] ?? $attrs['type'] ?? ''),
                ['', 'text/javascript', 'application/javascript'], true)) {
                return $open . $content . $close;
            }

            $local = $resolved[$url] ??= $this->localize($url, $approved[$url]) ?? '';
            if ($local !== '') {
                [$offset, $length, $quote] = $ranges[$field];
                $open = substr_replace($open, ' ' . $field . '=' . $quote . esc_url($local) . $quote, $offset, $length);
            }
            return $open . $content . $close;
        });
    }

    private function localize(string $url, string $extension): ?string
    {
        $directory = WPSC_CACHE_DIR . 'external-assets/';
        $key = hash('sha256', 'v2|' . $url);
        $name = $key . '.' . $extension;
        $file = $directory . $name;
        $local = content_url('/cache/wps-cache/external-assets/' . $name);
        if (is_file($file) && !is_link($file) && @filemtime($file) > time() - 7 * DAY_IN_SECONDS && @filesize($file) > 0) {
            return $local;
        }
        $failed = 'wpsc_asset_retry_' . $key;
        if (get_transient($failed) || !CacheDirectory::ensure($directory)) {
            return null;
        }
        $response = wp_safe_remote_get($url, ['timeout' => 4, 'redirection' => 0, 'limit_response_size' => self::MAX_BYTES + 1]);
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = wp_remote_retrieve_body($response);
            $type = strtolower(trim(explode(';', (string) ($response['headers']['content-type'] ?? ''))[0]));
            $allowed = $extension === 'css' ? ['text/css'] : ['application/javascript', 'text/javascript', 'application/x-javascript'];
            if (in_array($type, $allowed, true) && $body !== '' && strlen($body) <= self::MAX_BYTES &&
                !preg_match('~^\s*<~', $body)) {
                if ($extension === 'css') {
                    $body = StylesheetUrls::relocate($body, $url);
                } elseif (preg_match('~document\.currentScript|\bimport\s*\(|\bimportScripts\s*\(|sourceMappingURL\s*=~', $body)) {
                    $body = null;
                }
                if (is_string($body) && AtomicFileWriter::cache($file, $body)) {
                    return $local;
                }
            }
        }
        set_transient($failed, 1, 10 * MINUTE_IN_SECONDS);
        return null;
    }
}
