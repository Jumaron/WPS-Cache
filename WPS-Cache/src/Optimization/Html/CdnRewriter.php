<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;

/** Rewrite real asset attributes while preserving opaque script and template text. */
final readonly class CdnRewriter implements HtmlProcessor
{
    private const array TAGS = [
        'img' => true, 'source' => true, 'video' => true, 'audio' => true, 'input' => true,
        'script' => true, 'link' => true, 'a' => true, 'track' => true,
    ];
    private const array URLS = [
        'src' => true, 'href' => true, 'data-src' => true, 'data-wpsc-src' => true, 'poster' => true,
    ];
    private const array SETS = ['srcset' => true, 'data-srcset' => true, 'imagesrcset' => true];

    private string $siteOrigin;
    private string $scheme;
    /** @var array<string, string> */
    private array $origins;

    public function __construct(Settings $settings, ?string $siteUrl = null)
    {
        $site = parse_url($siteUrl ?? site_url()) ?: [];
        $this->scheme = strtolower($site['scheme'] ?? 'https');
        $this->siteOrigin = $this->origin($site);
        $origins = [];
        $default = $settings->string('cdn_url');
        if ($settings->enabled('cdn_enable') && $default !== '' && $this->siteOrigin !== '') {
            foreach (['css', 'js', 'media'] as $type) {
                $base = rtrim($settings->string('cdn_' . $type . '_url') ?: $default, '/');
                if (!filter_var(str_starts_with($base, '//') ? 'https:' . $base : $base, FILTER_VALIDATE_URL) ||
                    strpbrk($base, "\"'()<>\\\r\n") !== false) {
                    continue;
                }
                $parts = parse_url($base) ?: [];
                $origin = $this->origin($parts);
                if ($origin !== '' && $origin !== $this->siteOrigin && !isset($parts['query']) && !isset($parts['fragment'])) {
                    $origins[$type] = $base;
                }
            }
        }
        $this->origins = $origins;
    }

    public function process(string $html): string
    {
        if (!$this->origins || !str_contains($html, '.')) {
            return $html;
        }
        $profile = str_contains($html, 'wpsc-rendered-css-audit');
        $resolved = [];
        $remaining = 256;
        return HtmlDocument::rewrite($html, self::TAGS, function (
            string $name, string $open, string $content, string $close,
        ) use ($profile, &$resolved, &$remaining): string {
            if (($profile && $name === 'link') || !str_contains($open, '.')) {
                return $open . $content . $close;
            }
            $ranges = [];
            $attributes = HtmlDocument::attributes($open, $ranges);
            if (!$attributes || isset($attributes['integrity']) || isset($attributes['data-wpsc-keep'])) {
                return $open . $content . $close;
            }
            foreach (array_reverse($ranges, true) as $attribute => [$offset, $length, $quote]) {
                $url = $attributes[$attribute];
                $set = isset(self::SETS[$attribute]);
                if (!$set && !isset(self::URLS[$attribute])) {
                    continue;
                }
                // Preload, lazy-load and picture markup often share exact values.
                $value = $resolved[(int) $set][$url] ?? null;
                if ($value === null) {
                    $value = $set ? $this->candidates($url) : $this->assetUrl($url);
                    if ($remaining > 0 && strlen($url) <= 2048) {
                        $resolved[(int) $set][$url] = $value;
                        --$remaining;
                    }
                }
                if ($value !== $url) {
                    $field = ' ' . $attribute . '=' . $quote . esc_attr($value) . $quote;
                    $open = substr_replace($open, $field, $offset, $length);
                }
            }
            return $open . $content . $close;
        });
    }

    private function candidates(string $value): string
    {
        // Commas can be part of a URL, notably in data: images. Match complete
        // whitespace-delimited candidate URLs, keeping descriptors untouched.
        return preg_replace_callback('~(?:^|(?<=,))(\s*)(\S+)~', function (array $match): string {
            $url = rtrim($match[2], ',');
            return $match[1] . $this->assetUrl($url) . substr($match[2], strlen($url));
        }, $value) ?? $value;
    }

    /** Also used by explicit preloads and localized font-face rules. */
    public function assetUrl(string $url): string
    {
        if (!$this->origins || !str_contains($url, '.') || strpbrk($url, "\\\r\n\t ") !== false) {
            return $url;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $relative = $url;
        } else {
            $parts = parse_url($url);
            if (!$parts || $this->origin($parts) !== $this->siteOrigin || !isset($parts['path'])) {
                return $url;
            }
            $start = strpos($url, '/', strpos($url, '//') + 2);
            if ($start === false) {
                return $url;
            }
            $relative = substr($url, $start);
        }
        $path = substr($relative, 0, strcspn($relative, '?#'));
        if (str_starts_with($path, '//') || str_contains($path, '/wp-admin') ||
            preg_match('~(?:^|/)\.\.?(?:/|$)~', rawurldecode($path)) ||
            preg_match('~[?&](?:preview|_wpnonce|token|password|signature|x-amz-signature)=~i', $relative)) {
            return $url;
        }
        $type = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'css' => 'css',
            'js', 'mjs' => 'js',
            'webp', 'avif', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'mp4', 'webm', 'mp3', 'ogg',
            'woff', 'woff2', 'ttf', 'otf', 'vtt' => 'media',
            default => '',
        };
        return isset($this->origins[$type]) ? $this->origins[$type] . $relative : $url;
    }

    /** @param array<string, mixed> $parts */
    private function origin(array $parts): string
    {
        $scheme = strtolower($parts['scheme'] ?? $this->scheme);
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host']) ||
            isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }
}
