<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Optimization\Assets\StylesheetUrls;

/** Self-hosts administrator-approved external CSS/JS URLs in the plugin cache. */
final readonly class ExternalAssetLocalizer implements HtmlProcessor
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        $urls = $this->settings['self_host_asset_urls'] ?? [];
        if (!is_array($urls)) {
            return $html;
        }
        $replacements = [];
        foreach ($urls as $url) {
            if (!is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $escaped = esc_url($url);
            if ($escaped === '' || isset($replacements[$url]) || (!str_contains($html, $url) && !str_contains($html, $escaped))) {
                continue;
            }
            $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (!in_array($extension, ['css', 'js'], true)) {
                continue;
            }
            $local = $this->localize($url, $extension);
            if ($local !== null) {
                $replacements[$url] = $replacements[$escaped] = $local;
            }
        }
        return strtr($html, $replacements);
    }

    private function localize(string $url, string $extension): ?string
    {
        $directory = WPSC_CACHE_DIR . 'external-assets/';
        $name = hash('sha256', $url) . '.' . $extension;
        $file = $directory . $name;
        if (is_file($file) && filemtime($file) > time() - 7 * DAY_IN_SECONDS) {
            return content_url('/cache/wps-cache/external-assets/' . $name);
        }
        $response = wp_safe_remote_get($url, ['timeout' => 10, 'redirection' => 2, 'limit_response_size' => 2 * 1024 * 1024]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = wp_remote_retrieve_body($response);
        if ($body === '') {
            return null;
        }
        if ($extension === 'css') {
            $body = StylesheetUrls::rebase($body, $url);
        }
        return AtomicFileWriter::cache($file, $body)
            ? content_url('/cache/wps-cache/external-assets/' . $name)
            : null;
    }
}
