<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Optimization\OptimizationMode;

/** Opt-in non-blocking delivery for non-critical stylesheets, with noscript fallback. */
final readonly class CssDeliveryOptimizer implements HtmlProcessor
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        if (empty($this->settings['css_async']) || !OptimizationMode::allows($this->settings)
            || stripos($html, '<link') === false || stripos($html, 'stylesheet') === false) {
            return $html;
        }
        return HtmlDocument::rewrite($html, ['link' => true], static function (string $name, string $open): string {
            $ranges = [];
            $attributes = HtmlDocument::attributes($open, $ranges);
            if (!$attributes || !self::eligible($attributes)) {
                return $open;
            }
            [$offset, $length, $quote] = $ranges['rel'];
            $inner = $quote === '"' ? "'" : '"';
            $preload = ' rel=' . $quote . 'preload' . $quote . ' as=' . $quote . 'style' . $quote
                . ' onload=' . $quote . 'this.onload=null;this.rel=' . $inner . 'stylesheet' . $inner . $quote;
            return substr_replace($open, $preload, $offset, $length) . '<noscript>' . $open . '</noscript>';
        });
    }

    /** @param array<string, string> $attributes */
    public static function eligible(array $attributes): bool
    {
        return strtolower(trim($attributes['rel'] ?? '')) === 'stylesheet'
            && trim($attributes['href'] ?? '') !== ''
            && in_array(strtolower(trim($attributes['media'] ?? '')), ['', 'all'], true)
            && !array_intersect_key($attributes, [
                'data-wpsc-critical' => true, 'data-wpsc-keep' => true, 'onload' => true, 'onerror' => true,
                'disabled' => true, 'as' => true, 'title' => true, 'blocking' => true,
            ]);
    }
}
