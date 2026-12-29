<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Optimization\Media\ImageVariants;
use WPSCache\Optimization\Media\UploadPaths;

/** Serve existing WebP/AVIF variants with the original asset as fallback. */
final class NextGenImageDelivery implements HtmlProcessor
{
    /** @var list<string> */
    private array $formats = [];
    /** @var array<string, array<string, string>> */
    private array $variants = [];
    private readonly string $origin;
    private ?UploadPaths $uploads = null;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings)
    {
        foreach (['avif', 'webp'] as $format) {
            if (!empty($settings['image_generate_' . $format])) {
                $this->formats[] = $format;
            }
        }
        $this->origin = !empty($settings['cdn_enable'])
            ? rtrim((string) (($settings['cdn_media_url'] ?? '') ?: ($settings['cdn_url'] ?? '')), '/')
            : '';
    }

    public function process(string $html): string
    {
        if ($this->formats === [] || !preg_match('~\.(?:jpe?g|png)\b~i', $html)) {
            return $html;
        }
        $this->variants = [];
        $this->uploads = new UploadPaths();
        $preloads = [];
        $html = preg_replace_callback(
            '~(?:<!--.*?-->|<(?<skip>picture|script|style|textarea|template|noscript)\b[^>]*>.*?</\k<skip>\s*>)(*SKIP)(*F)|<img\b[^>]*\ssrc=["\'](?<src>[^"\']+\.(?:jpe?g|png)(?:[?#][^"\']*)?)["\'][^>]*>~is',
            function (array $match) use (&$preloads): string {
                $url = html_entity_decode($match['src'], ENT_QUOTES | ENT_HTML5);
                $variants = $this->variants($url);
                if (!$variants) {
                    return $match[0];
                }
                // Preserve the browser's width choices. A single full-size source
                // must never supersede a responsive WordPress image.
                $sizes = '';
                if (preg_match('~\ssrcset\s*=\s*(["\'])(.*?)\1~is', $match[0], $set)) {
                    $candidates = [];
                    foreach (explode(',', $set[2]) as $candidate) {
                        if (!preg_match('~^\s*(\S+)\s+(\d+w|\d+(?:\.\d+)?x)\s*$~D', $candidate, $parts)) {
                            return $match[0];
                        }
                        $available = $this->variants(html_entity_decode($parts[1], ENT_QUOTES | ENT_HTML5));
                        $variants = array_intersect_key($variants, $available);
                        if (!$variants) {
                            return $match[0];
                        }
                        foreach ($variants as $format => $_) {
                            $candidates[$format][] = $available[$format] . ' ' . $parts[2];
                        }
                    }
                    foreach ($variants as $format => $_) {
                        $variants[$format] = implode(', ', $candidates[$format]);
                    }
                    if (preg_match('~\ssizes\s*=\s*(["\'])(.*?)\1~is', $match[0], $size)) {
                        $sizes = ' sizes="' . esc_attr(html_entity_decode($size[2], ENT_QUOTES | ENT_HTML5)) . '"';
                    }
                }
                $sources = '';
                foreach ($variants as $format => $variant) {
                    $sources .= '<source type="image/' . $format . '" srcset="' . $variant . '"' . $sizes . '>';
                }
                $first = array_key_first($variants);
                $preloads[$url] = '<link rel="preload" as="image" type="image/' . $first . '" href="'
                    . $this->variants($url)[$first] . '"'
                    . (isset($candidates) ? ' imagesrcset="' . $variants[$first] . '"' . str_replace(' sizes=', ' imagesizes=', $sizes) : '')
                    . ' fetchpriority="high">';
                return '<picture>' . $sources . $match[0] . '</picture>';
            },
            $html,
        ) ?? $html;

        if ($preloads !== []) {
            $html = preg_replace_callback(
                '~<link rel="preload" as="image" href="([^"]+)"(?: imagesrcset="[^"]*" imagesizes="[^"]*")? fetchpriority="high">~',
                static fn(array $m): string => $preloads[html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)] ?? $m[0],
                $html,
            ) ?? $html;
        }
        if (stripos($html, 'background') === false) {
            return $html;
        }
        return preg_replace_callback(
            '~(?:<!--.*?-->|<(?:script|style|textarea)\b[^>]*>.*?</(?:script|style|textarea)\s*>)(*SKIP)(*F)|(background(?:-image)?)\s*:\s*url\(\s*(["\']?)([^)"\']+\.(?:jpe?g|png)(?:[?#][^)"\']*)?)\2\s*\)~is',
            function (array $match): string {
                $url = html_entity_decode(trim($match[3]), ENT_QUOTES | ENT_HTML5);
                $candidates = [];
                foreach ($this->variants($url) as $format => $variant) {
                    $candidates[] = 'url(&quot;' . $variant . '&quot;) type(&quot;image/' . $format . '&quot;)';
                }
                if ($candidates === []) {
                    return $match[0];
                }
                $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                $mime = $extension === 'png' ? 'image/png' : 'image/jpeg';
                $fallback = esc_url($this->uploads->mediaUrl($url, $this->origin));
                $candidates[] = 'url(&quot;' . $fallback . '&quot;) type(&quot;' . $mime . '&quot;)';
                return strtolower($match[1]) . ':image-set(' . implode(',', $candidates) . ')';
            },
            $html,
        ) ?? $html;
    }

    /** @return array<string, string> */
    private function variants(string $url): array
    {
        if (isset($this->variants[$url])) {
            return $this->variants[$url];
        }
        $path = $this->uploads->path($url);
        $variants = [];
        if ($path !== null) {
            $generated = ImageVariants::generatedFiles($path);
            $length = strcspn($url, '?#');
            $prefix = substr($url, 0, $length) . '.';
            $suffix = substr($url, $length);
            foreach ($this->formats as $format) {
                if (isset($generated[$format])) {
                    $variants[$format] = esc_url($this->uploads->mediaUrl($prefix . $format . $suffix, $this->origin));
                }
            }
        }
        return $this->variants[$url] = $variants;
    }
}
