<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;

/** Optional Google Fonts localization and inline font display policy. */
final class FontOptimizer implements HtmlProcessor
{
    private const int MAX_FONT = 2097152;
    private const int MAX_CSS = 262144;
    private const string URL = '~url\(\s*(["\']?)([^"\'()\s]+)\1\s*\)~i';
    private readonly string $fontCacheDir;
    private readonly string $fontCacheUrl;
    private readonly string $subset;
    private readonly ?CdnRewriter $cdn;
    /** @var array<string, true> */
    private array $preloaded = [];
    /** @var array<string, bool> */
    private array $localized = [];
    private int $deadline = 0;

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings)
    {
        $this->fontCacheDir = WPSC_CACHE_DIR . 'fonts/';
        $this->fontCacheUrl = content_url('cache/wps-cache/fonts/');
        $text = trim((string) ($settings['font_subset_text'] ?? ''));
        $this->subset = preg_match('/^.{0,512}/us', $text, $match) ? $match[0] : '';
        $this->cdn = !empty($settings['cdn_enable']) ? new CdnRewriter(new Settings($settings)) : null;
    }

    public function process(string $html): string
    {
        $google = !empty($this->settings['font_localize_google']) && stripos($html, 'fonts.googleapis.com') !== false;
        $swap = !empty($this->settings['font_display_swap']) && stripos($html, '@font-face') !== false;
        $system = !empty($this->settings['font_system_stack']) && !str_contains($html, 'wpsc-system-font');
        if (!$google && !$swap && !$system) {
            return $html;
        }
        $this->localized = $this->preloaded = [];
        $this->deadline = hrtime(true) + 5_000_000_000;
        $connected = false;
        return HtmlDocument::rewrite($html, ['link' => true, 'style' => true, '/head' => true], function (
            string $name, string $open, string $content, string $close,
        ) use ($google, $swap, $system, &$connected): string {
            if ($name === '/head') {
                $extra = $system ? '<style id="wpsc-system-font">:root{--wpsc-system-font:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}body{font-family:var(--wpsc-system-font)}</style>' : '';
                if (!$connected && in_array(false, $this->localized, true)) {
                    $extra .= '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
                }
                return $extra . $open;
            }
            if ($name === 'style') {
                if ($swap && !preg_match('~\s(?:nonce|data-wpsc-keep)\b~i', $open)) {
                    $content = self::swapDisplay($content);
                }
                return $open . $content . $close;
            }
            if (!$google) {
                return $open;
            }
            $attrs = HtmlDocument::attributes($open);
            $href = $attrs['href'] ?? '';
            $rel = strtolower(trim($attrs['rel'] ?? ''));
            if ($rel === 'preconnect' && rtrim($href, '/') === 'https://fonts.gstatic.com') {
                $connected = true;
            }
            if ($rel === 'preload' && ($attrs['as'] ?? '') === 'font') {
                $this->preloaded[$href] = true;
            }
            if ($rel !== 'stylesheet' || !preg_match('~^(?:https?:)?//fonts\.googleapis\.com/css2?\?~i', $href) ||
                !in_array(strtolower(trim($attrs['media'] ?? '')), ['', 'all'], true) ||
                array_intersect(['nonce', 'integrity', 'disabled', 'title', 'onload', 'onerror', 'data-wpsc-keep'], array_keys($attrs))) {
                return $open;
            }
            return $this->localizeGoogleFont($href, $open);
        });
    }

    private function localizeGoogleFont(string $href, string $original): string
    {
        $url = $this->canonicalizeUrl($href);
        $hash = hash('sha256', $this->fontCacheUrl . '|' . $url);
        if (isset($this->localized[$hash])) {
            return $this->localized[$hash] ? '' : $original;
        }
        $this->localized[$hash] = false;
        $file = $this->fontCacheDir . $hash . '.css';
        if (is_file($file) && !is_link($file) && @filemtime($file) > time() - MONTH_IN_SECONDS) {
            $css = @file_get_contents($file, false, null, 0, self::MAX_CSS + 1);
            if (is_string($css) && $this->available($css)) {
                $this->localized[$hash] = true;
                return $this->formatCss($css, $hash);
            }
        }
        $retry = 'wpsc_font_retry_' . $hash;
        if (get_transient($retry) || !CacheDirectory::ensure($this->fontCacheDir)) {
            return $original;
        }
        $css = $this->downloadAndProcessFont($url);
        if ($css === null) {
            set_transient($retry, 1, MINUTE_IN_SECONDS);
            return $original;
        }
        AtomicFileWriter::cache($file, $css);
        $this->localized[$hash] = true;
        return $this->formatCss($css, $hash);
    }

    private function available(string $css): bool
    {
        if (strlen($css) > self::MAX_CSS || str_contains($css, '<') || !preg_match_all(self::URL, $css, $matches)) {
            return false;
        }
        foreach (array_unique($matches[2]) as $url) {
            $path = $this->fontCacheDir . basename($url);
            if (!str_starts_with($url, $this->fontCacheUrl) || !is_file($path) || is_link($path)) {
                return false;
            }
        }
        return true;
    }

    private function formatCss(string $css, string $hash): string
    {
        if (!empty($this->settings['font_display_swap'])) {
            $css = self::swapDisplay($css);
        }
        $preloads = '';
        if ($this->cdn || !empty($this->settings['font_auto_preload_localized'])) {
            $css = preg_replace_callback(self::URL, function (array $match) use (&$preloads): string {
                $url = $this->cdn?->assetUrl($match[2]) ?? $match[2];
                if (!empty($this->settings['font_auto_preload_localized']) && count($this->preloaded) < 4 && !isset($this->preloaded[$url])) {
                    $this->preloaded[$url] = true;
                    $type = strtolower(pathinfo($url, PATHINFO_EXTENSION));
                    $preloads .= '<link rel="preload" as="font" type="font/' . esc_attr($type) . '" href="' . esc_url($url) . '" crossorigin>';
                }
                return 'url("' . $url . '")';
            }, $css) ?? $css;
        }
        return $preloads . '<style id="wpsc-local-font-' . substr($hash, 0, 12) . '">' . $css . '</style>';
    }

    private function downloadAndProcessFont(string $url): ?string
    {
        if (hrtime(true) >= $this->deadline) {
            return null;
        }
        $response = wp_safe_remote_get($url, [
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'timeout' => 3, 'redirection' => 0, 'limit_response_size' => self::MAX_CSS + 1,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $css = wp_remote_retrieve_body($response);
        if ($css === '' || strlen($css) > self::MAX_CSS || str_contains($css, '<') || str_contains($css, '\\')) {
            return null;
        }
        $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? '';
        if (trim((string) preg_replace('~@font-face\s*\{[^{}]*\}~i', '', $css)) !== '' ||
            !preg_match_all(self::URL, $css, $matches) || count($matches[0]) !== substr_count(strtolower($css), 'url(')) {
            return null;
        }
        $replacements = [];
        foreach ($matches[2] as $i => $remote) {
            if (!isset($replacements[$matches[0][$i]])) {
                if (!str_starts_with($remote, 'https://fonts.gstatic.com/')) {
                    return null;
                }
                $local = $this->downloadFontFile($remote);
                if ($local === null) {
                    return null;
                }
                $replacements[$matches[0][$i]] = 'url("' . $local . '")';
            }
        }
        $css = strtr($css, $replacements);
        return strlen($css) <= self::MAX_CSS ? $css : null;
    }

    private static function swapDisplay(string $css): string
    {
        if (stripos($css, '@font-face') === false) {
            return $css;
        }
        $pattern = <<<'PATTERN'
~(?:/\*.*?\*/|"(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+')(*SKIP)(*F)|@font-face\s*\{([^{}]+)\}~is
PATTERN;
        return preg_replace_callback($pattern, static function (array $match): string {
            $body = $match[1];
            $body = preg_replace('/(^|;)\s*font-display\s*:\s*[\w-]+/i', '$1font-display:swap', $body, -1, $changes) ?? $body;
            if (!$changes) {
                $body = rtrim($body, " \t\n\r;") . ';font-display:swap';
            }
            return '@font-face{' . $body . '}';
        }, $css) ?? $css;
    }

    private function downloadFontFile(string $url): ?string
    {
        $name = hash('sha256', $url . '|' . $this->subset);
        foreach (['woff2', 'woff', 'ttf', 'otf'] as $ext) {
            $file = $this->fontCacheDir . $name . '.' . $ext;
            if (is_file($file) && !is_link($file) && @filesize($file) > 0) {
                return $this->fontCacheUrl . $name . '.' . $ext;
            }
        }
        if (hrtime(true) >= $this->deadline) {
            return null;
        }
        $response = wp_safe_remote_get($url, ['timeout' => 3, 'redirection' => 0, 'limit_response_size' => self::MAX_FONT + 1]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $body = wp_remote_retrieve_body($response);
        $extension = $this->extension($body);
        if ($extension === null) {
            return null;
        }
        $processed = apply_filters('wpsc_process_local_font', $this->processWithFontTools($body, $extension), $url, $this->settings);
        if (is_array($processed) && is_string($processed['body'] ?? null) && $this->extension($processed['body']) !== null) {
            $body = $processed['body'];
            $extension = $this->extension($body);
        }
        $name .= '.' . $extension;
        return AtomicFileWriter::cache($this->fontCacheDir . $name, $body) ? $this->fontCacheUrl . $name : null;
    }

    private function extension(string $body): ?string
    {
        if (strlen($body) < 12 || strlen($body) > self::MAX_FONT) {
            return null;
        }
        return match (substr($body, 0, 4)) {
            'wOF2' => 'woff2', 'wOFF' => 'woff', 'OTTO' => 'otf', "\x00\x01\x00\x00", 'true' => 'ttf',
            default => null,
        };
    }

    /** @return array{body: string, extension: string} */
    private function processWithFontTools(string $body, string $extension): array
    {
        $fallback = compact('body', 'extension');
        if ($this->subset === '' || !defined('WPSC_PYFTSUBSET_BINARY') || !function_exists('proc_open')) {
            return $fallback;
        }
        $binary = realpath((string) WPSC_PYFTSUBSET_BINARY);
        if ($binary === false || !is_file($binary) || !in_array(strtolower(basename($binary)), ['pyftsubset', 'pyftsubset.exe'], true)) {
            return $fallback;
        }
        $source = @tempnam($this->fontCacheDir, 'wpsc_font_source_');
        $target = @tempnam($this->fontCacheDir, 'wpsc_font_target_');
        try {
            if (!$source || !$target || @file_put_contents($source, $body, LOCK_EX) !== strlen($body)) {
                return $fallback;
            }
            $command = [$binary, $source, '--output-file=' . $target, '--flavor=woff2', '--text=' . $this->subset, '--layout-features=*', '--no-hinting'];
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = @proc_open($command, [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) {
                return $fallback;
            }
            while (proc_get_status($process)['running']) {
                if (hrtime(true) >= $this->deadline) {
                    proc_terminate($process);
                    break;
                }
                usleep(10000);
            }
            $converted = proc_close($process) === 0 ? @file_get_contents($target, false, null, 0, self::MAX_FONT + 1) : false;
            return is_string($converted) && $this->extension($converted) === 'woff2'
                ? ['body' => $converted, 'extension' => 'woff2'] : $fallback;
        } finally {
            if ($source) {
                @unlink($source);
            }
            if ($target) {
                @unlink($target);
            }
        }
    }

    private function canonicalizeUrl(string $url): string
    {
        // WordPress add_query_arg and parse_str collapse repeated family keys.
        $params = [];
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            $key = urldecode(explode('=', $pair, 2)[0]);
            if ($pair !== '' && !in_array($key, ['ver', 'version', 'timestamp', 'time'], true) &&
                !($key === 'text' && $this->subset !== '')) {
                $params[] = $pair;
            }
        }
        if ($this->subset !== '') {
            $params[] = 'text=' . rawurlencode($this->subset);
        }
        sort($params, SORT_STRING);
        return 'https://fonts.googleapis.com' . parse_url($url, PHP_URL_PATH) . '?' . implode('&', $params);
    }
}
