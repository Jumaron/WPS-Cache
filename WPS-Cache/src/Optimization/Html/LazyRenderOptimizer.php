<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;

/** Applies content-visibility to administrator-selected below-fold selectors. */
final readonly class LazyRenderOptimizer implements HtmlProcessor
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        $selectors = $this->settings['lazy_render_selectors'] ?? [];
        $end = stripos($html, '</head>');
        if ($end === false || !is_array($selectors) || $selectors === [] || str_contains($html, 'id="wpsc-lazy-render"')) {
            return $html;
        }
        $safe = array_unique(array_filter($selectors, static fn(mixed $selector): bool => is_string($selector) && preg_match('/^[.#]?[a-zA-Z][a-zA-Z0-9_-]*$/', $selector) === 1));
        if ($safe === []) {
            return $html;
        }
        $style = '<style id="wpsc-lazy-render">' . implode(',', $safe) . '{content-visibility:auto;contain-intrinsic-size:auto 800px}</style>';
        return substr_replace($html, $style, $end, 0);
    }
}
