<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;

/** Add explicit hints to the document head without duplicating existing links. */
final readonly class ResourceHintOptimizer implements HtmlProcessor
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        if (stripos($html, '<head') === false) {
            return $html;
        }
        $cdn = !empty($this->settings['cdn_enable']) && !str_contains($html, 'wpsc-rendered-css-audit')
            ? new CdnRewriter(new Settings($this->settings)) : null;
        $links = [];
        $connected = [];
        $local = $this->origin(home_url('/'));
        foreach ($this->lines('preconnect_urls') as $url) {
            $origin = $this->origin($url);
            if ($origin !== '' && $origin !== $local) {
                $connected[parse_url($origin, PHP_URL_HOST)] = true;
                $links['preconnect ' . $origin] = '<link rel="preconnect" href="' . esc_url($origin) . '" crossorigin>';
            }
        }
        foreach ($this->lines('dns_prefetch_urls') as $url) {
            $host = parse_url($this->origin($url), PHP_URL_HOST);
            if (is_string($host) && !isset($connected[$host]) && $host !== parse_url($local, PHP_URL_HOST)) {
                $links['dns-prefetch ' . $host] = '<link rel="dns-prefetch" href="//' . esc_attr($host) . '">';
            }
        }
        $fonts = array_fill_keys($this->lines('font_preload_urls'), true);
        foreach (array_unique([...$this->lines('resource_preload_urls'), ...array_keys($fonts)]) as $url) {
            $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $as = isset($fonts[$url]) ? 'font' : match ($extension) {
                'woff', 'woff2', 'ttf', 'otf' => 'font',
                'jpg', 'jpeg', 'png', 'webp', 'avif', 'svg', 'gif' => 'image',
                'css' => 'style',
                'js', 'mjs' => 'script',
                default => 'fetch',
            };
            $url = $cdn?->assetUrl($url) ?? $url;
            $crossorigin = $as === 'font' || $as === 'fetch' ? ' crossorigin' : '';
            $links['preload ' . $url] = '<link rel="preload" href="' . esc_url($url) . '" as="' . $as . '"' . $crossorigin . '>';
        }
        if (!$links) {
            return $html;
        }

        $inside = false;
        return HtmlDocument::rewrite($html, ['head' => true, 'link' => true, '/head' => true],
            function (string $name, string $open) use (&$inside, &$links): string {
                if ($name === 'head') {
                    $inside = true;
                } elseif ($inside && $name === '/head') {
                    $inside = false;
                    return implode('', $links) . $open;
                } elseif ($inside && $name === 'link') {
                    $attrs = HtmlDocument::attributes($open);
                    $href = $attrs['href'] ?? '';
                    $rel = strtolower(trim($attrs['rel'] ?? ''));
                    if ($rel === 'preload' || $rel === 'modulepreload') {
                        unset($links['preload ' . $href]);
                    } elseif ($rel === 'preconnect' || $rel === 'dns-prefetch') {
                        $origin = $this->origin($href);
                        unset($links['dns-prefetch ' . parse_url($origin, PHP_URL_HOST)]);
                        if ($rel === 'preconnect') {
                            unset($links['preconnect ' . $origin]);
                        }
                    }
                }
                return $open;
            });
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? (is_ssl() ? 'https' : 'http'));
        if (empty($parts['host']) || !in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($parts['host']) . ($port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port);
    }

    /** @return list<string> */
    private function lines(string $key): array
    {
        $value = $this->settings[$key] ?? [];
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter($value, static function (mixed $item): bool {
            if (!is_string($item) || preg_match('~[\x00-\x20\x7f\\\\]~', $item)) {
                return false;
            }
            if (str_starts_with($item, '/') && !str_starts_with($item, '//')) {
                return true;
            }
            return preg_match('~^(?:https?:)?//~i', $item) === 1 &&
                filter_var(str_starts_with($item, '//') ? 'https:' . $item : $item, FILTER_VALIDATE_URL) !== false &&
                parse_url($item, PHP_URL_USER) === null;
        }));
    }
}
