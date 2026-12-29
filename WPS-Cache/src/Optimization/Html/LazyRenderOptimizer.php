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
        if (!is_array($selectors) || $selectors === [] || stripos($html, '</head>') === false
            || stripos($html, 'wpsc-lazy-render') !== false) {
            return $html;
        }
        $safe = [];
        foreach ($selectors as $selector) {
            if (!is_string($selector)) {
                continue;
            }
            $selector = trim($selector);
            if (preg_match('/^[.#]?[a-zA-Z_][a-zA-Z0-9_-]*$/D', $selector) && !in_array(strtolower($selector), ['html', 'body', 'head'], true)) {
                $safe[$selector] = true;
            }
        }
        if ($safe === []) {
            return $html;
        }
        $style = '<style id="wpsc-lazy-render">' . implode(',', array_keys($safe)) . '{content-visibility:auto;contain-intrinsic-block-size:auto 800px}</style>';
        return HtmlDocument::rewrite($html, ['/head' => true], static fn(string $name, string $tag): string => $style . $tag);
    }
}
