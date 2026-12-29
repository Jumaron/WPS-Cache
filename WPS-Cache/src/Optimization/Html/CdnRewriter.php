<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;

/** Rewrites local static-asset URLs to a configured CDN origin. */
final readonly class CdnRewriter implements HtmlProcessor
{
    /** @var list<string> */
    private const EXTENSIONS = [
        'webp',
        'avif',
        'png',
        'jpg',
        'jpeg',
        'gif',
        'svg',
        'css',
        'js',
        'mp4',
        'webm',
        'woff',
        'woff2',
        'ttf',
    ];

    private string $siteUrl;
    private string $cdnUrl;
    /** @var array<string, string> */
    private array $origins;

    public function __construct(private Settings $settings, ?string $siteUrl = null)
    {
        $this->siteUrl = $siteUrl ?? site_url();
        $this->cdnUrl = rtrim($settings->string('cdn_url'), '/');
        $this->origins = [
            'css' => rtrim($settings->string('cdn_css_url') ?: $this->cdnUrl, '/'),
            'js' => rtrim($settings->string('cdn_js_url') ?: $this->cdnUrl, '/'),
            'media' => rtrim($settings->string('cdn_media_url') ?: $this->cdnUrl, '/'),
        ];
    }

    public function process(string $html): string
    {
        if (!$this->settings->enabled('cdn_enable') || $this->cdnUrl === '') {
            return $html;
        }

        $siteHost = parse_url($this->siteUrl, PHP_URL_HOST);
        $cdnHost = parse_url($this->cdnUrl, PHP_URL_HOST);
        if (!is_string($siteHost) || !is_string($cdnHost) || strcasecmp($siteHost, $cdnHost) === 0) {
            return $html;
        }

        $extensions = implode('|', self::EXTENSIONS);
        $host = preg_quote($siteHost, '~');
        $asset = '(?:(?:https?:)?//' . $host . ')?/(?!/)([^?#\s,"\']+\.(' . $extensions . '))([?#][^,\s"\']*)?';
        $pattern = '~\b((?:data-)?src|href)=(["\'])(' . $asset . ')\2~i';
        $html = preg_replace_callback($pattern, function (array $match): string {
            return $match[1] . '=' . $match[2] . $this->rewrite($match[3], $match[4], $match[5], $match[6] ?? '') . $match[2];
        }, $html) ?? $html;

        if (stripos($html, 'srcset=') === false) {
            return $html;
        }
        // Only a complete candidate at a URL boundary is eligible. A slash in
        // another origin's absolute URL must never become a local path.
        $candidate = '~(?<![^\s,])' . $asset . '(?=[\s,]|$)~i';
        return preg_replace_callback('~\b((?:data-)?srcset)=(["\'])(.*?)\2~is', function (array $attribute) use ($candidate): string {
            $value = preg_replace_callback($candidate, fn(array $match): string =>
                $this->rewrite($match[0], $match[1], $match[2], $match[3] ?? ''), $attribute[3]);
            return $attribute[1] . '=' . $attribute[2] . ($value ?? $attribute[3]) . $attribute[2];
        }, $html) ?? $html;
    }

    private function rewrite(string $url, string $path, string $extension, string $suffix): string
    {
        if (str_contains($path, 'wp-admin') || str_contains($url, 'preview=true')) {
            return $url;
        }
        $type = match (strtolower($extension)) {
            'css' => 'css',
            'js' => 'js',
            default => 'media',
        };
        return $this->origins[$type] . '/' . $path . $suffix;
    }
}
