<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use DOMDocument;
use WPSCache\Contracts\HtmlProcessor;

/** Experimental removal of simple class, ID and tag rules absent from the document. */
final class InlineCssPruner implements HtmlProcessor
{
    private const SAFELIST = [
        'active', 'open', 'show', 'visible', 'hidden', 'error', 'success', 'admin-bar', 'cookie',
        'is-', 'has-', 'screen-reader', 'focus', 'current-', 'loading', 'selected', 'disabled',
    ];
    private const BOUNDARY = <<<'REGEX'
~
    "(?:[^"\\]++|\\.)*+" (*SKIP)(*F)
    | '(?:[^'\\]++|\\.)*+' (*SKIP)(*F)
    | /\*.*?\*/ (*SKIP)(*F) | \\. (*SKIP)(*F)
    | [;{}"'] | /\*
~sx
REGEX;

    private readonly string $safelistRegex;
    /** @var array<string, true> */
    private array $present = [];

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings)
    {
        $patterns = [];
        foreach (array_merge(self::SAFELIST, (array) ($settings['css_safelist'] ?? [])) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $patterns[trim($item)] = str_replace('\*', '.*', preg_quote(trim($item), '~'));
            }
        }
        $this->safelistRegex = '~' . implode('|', $patterns) . '~';
    }

    /** Compatibility entry point for callers that already own a document. */
    public function processDom(DOMDocument $dom): void
    {
        if (empty($this->settings['remove_unused_css'])) {
            return;
        }
        $this->present = [];
        foreach ($dom->getElementsByTagName('*') as $node) {
            $this->record(strtolower($node->nodeName), $node->getAttribute('id'), $node->getAttribute('class'));
        }
        $remove = [];
        foreach ($dom->getElementsByTagName('style') as $style) {
            if ($style->hasAttribute('data-wpsc-critical') || $style->hasAttribute('data-wpsc-keep') || $style->hasAttribute('nonce')) {
                continue;
            }
            $css = $this->treeShakeCss($style->textContent);
            if (trim($css) === '') {
                $remove[] = $style;
            } elseif ($css !== $style->textContent) {
                $style->textContent = $css;
            }
        }
        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }
        $this->present = [];
    }

    public function process(string $html): string
    {
        if (empty($this->settings['remove_unused_css']) || stripos($html, '<style') === false
            || stripos($html, '<template') !== false) {
            return $html;
        }
        $this->present = [];
        $valid = true;
        $complete = false;
        $styles = [];
        HtmlDocument::rewrite($html, ['*' => true], function (
            string $name, string $open, string $body, string $close, int $start,
        ) use (&$valid, &$styles): string {
            $attributes = $name === 'style' || stripos($open, 'class') !== false || stripos($open, 'id') !== false
                ? HtmlDocument::attributes($open) : [];
            if ($attributes === null) {
                $valid = false;
            } elseif ($name === 'style' && strtolower($attributes['type'] ?? 'text/css') === 'text/css'
                && !isset($attributes['data-wpsc-critical']) && !isset($attributes['data-wpsc-keep']) && !isset($attributes['nonce'])) {
                $styles[] = [$start, $open, $body, $close];
            }
            $this->record($name, $attributes['id'] ?? '', $attributes['class'] ?? '');
            return $open . $body . $close;
        }, $complete);
        if (!$complete || !$valid) {
            $this->present = [];
            return $html;
        }
        $offset = 0;
        $result = '';
        foreach ($styles as [$start, $open, $css, $close]) {
            $updated = $this->treeShakeCss($css);
            if ($updated !== $css) {
                $result .= substr($html, $offset, $start - $offset);
                $result .= trim($updated) === '' ? '' : $open . $updated . $close;
                $offset = $start + strlen($open) + strlen($css) + strlen($close);
            }
        }
        $this->present = [];
        return $offset === 0 ? $html : $result . substr($html, $offset);
    }

    private function record(string $name, string $id, string $classes): void
    {
        $this->present[$name] = true;
        if ($id !== '') {
            $this->present['#' . $id] = true;
        }
        if ($classes !== '') {
            foreach (preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
                $this->present['.' . $class] = true;
            }
        }
    }

    /** Walk complete rules in place. Unknown blocks and malformed input are retained. */
    private function treeShakeCss(string $css, int $depth = 0): string
    {
        if ($depth >= 12 || strlen($css) > 1024 * 1024) {
            return $css;
        }
        $start = $offset = $level = $open = $copied = 0;
        $output = '';
        while (preg_match(self::BOUNDARY, $css, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$token, $index] = $match[0];
            $offset = $index + 1;
            if ($token === ';') {
                if ($level === 0) {
                    $start = $offset;
                }
                continue;
            }
            if ($token === '{') {
                if ($level++ === 0) {
                    $open = $index;
                }
                continue;
            }
            if ($token !== '}' || --$level < 0) {
                return $css;
            }
            if ($level !== 0) {
                continue;
            }
            $selector = trim(substr($css, $start, $open - $start));
            if (preg_match('/^@(?:media|supports|layer|container|scope)\b/i', $selector)) {
                $inner = substr($css, $open + 1, $index - $open - 1);
                $kept = $this->treeShakeCss($inner, $depth + 1);
                if ($kept !== $inner) {
                    $output .= substr($css, $copied, $open + 1 - $copied) . $kept;
                    $copied = $index;
                }
            } elseif (!$this->shouldKeep($selector)) {
                $output .= substr($css, $copied, $start - $copied);
                $copied = $offset;
            }
            $start = $offset;
        }
        return $level !== 0 || preg_last_error() !== PREG_NO_ERROR || $copied === 0
            ? $css : $output . substr($css, $copied);
    }

    private function shouldKeep(string $selector): bool
    {
        if (!preg_match('/^[.#]?[a-zA-Z_][a-zA-Z0-9_-]*$/D', $selector)) {
            return true;
        }
        $key = $selector[0] === '#' || $selector[0] === '.' ? $selector : strtolower($selector);
        return isset($this->present[$key]) || preg_match($this->safelistRegex, $selector) !== 0;
    }
}
