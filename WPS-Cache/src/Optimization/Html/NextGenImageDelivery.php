<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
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
        $html = preg_replace_callback(
            '~<picture\b[^>]*>.*?</picture\s*>(*SKIP)(*F)|<img\b[^>]*\ssrc=["\']([^"\']+\.(?:jpe?g|png)(?:[?#][^"\']*)?)["\'][^>]*>~is',
            function (array $match): string {
                $url = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
                $sources = '';
                foreach ($this->variants($url) as $format => $variant) {
                    $sources .= '<source type="image/' . $format . '" srcset="' . $variant . '">';
                }
                return $sources === '' ? $match[0] : '<picture>' . $sources . $match[0] . '</picture>';
            },
            $html,
        ) ?? $html;

        if (stripos($html, 'background') === false) {
            return $html;
        }
        return preg_replace_callback(
            '~(background(?:-image)?)\s*:\s*url\(\s*(["\']?)([^)"\']+\.(?:jpe?g|png)(?:[?#][^)"\']*)?)\2\s*\)~i',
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
            $base = substr($path, 0, (int) strrpos($path, '.') + 1);
            $length = strcspn($url, '?#');
            $prefix = substr($url, 0, (int) strrpos(substr($url, 0, $length), '.') + 1);
            $suffix = substr($url, $length);
            foreach ($this->formats as $format) {
                if (is_file($base . $format)) {
                    $variants[$format] = esc_url($this->uploads->mediaUrl($prefix . $format . $suffix, $this->origin));
                }
            }
        }
        return $this->variants[$url] = $variants;
    }
}
