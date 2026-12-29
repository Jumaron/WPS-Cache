<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use DOMDocument;

/** Preserve untouched markup and isolate libxml state for existing DOM callers. */
final class HtmlDocument
{
    private const PREFIX = '<?xml encoding="utf-8" ?>';
    private const TAG = <<<'REGEX'
~
    <!--.*?--> (*SKIP)(*F)
    | <(__TAGS__)(?=[\s/>]) (?:[^"'<>]++|"[^"]*"|'[^']*')*+ >
    | </?[a-z] (?:[^"'<>]++|"[^"]*"|'[^']*')*+ > (*SKIP)(*F)
    | <!-- | <[a-z]
~isx
REGEX;
    private const ATTRIBUTE = <<<'REGEX'
~\G\s+([^\s=/"'<>]+)(?:\s*=\s*("[^"]*"|'[^']*'|[^\s"'=<>]+))?~s
REGEX;
    private const OPAQUE = [
        'script' => true, 'style' => true, 'noscript' => true, 'template' => true, 'textarea' => true,
        'title' => true, 'iframe' => true, 'xmp' => true, 'noembed' => true, 'noframes' => true,
        'svg' => true, 'math' => true,
    ];

    /**
     * Edit only requested elements, preserving all other bytes. A missing end tag
     * or ambiguous nested template cancels the entire pass.
     * @param array<string, true> $targets
     * @param callable(string, string, string, string, int): string $replace
     */
    public static function rewrite(string $html, array $targets, callable $replace, bool &$complete = false): string
    {
        $complete = false;
        $offset = $copied = 0;
        $result = '';
        // Skip irrelevant tags in PCRE instead of allocating an array per HTML element in PHP.
        $names = isset($targets['*']) ? '/?[a-z][a-z0-9._:-]*+'
            : implode('|', array_map(static fn(string $tag): string => preg_quote($tag, '~'), array_keys(self::OPAQUE + $targets)));
        $pattern = str_replace('__TAGS__', $names, self::TAG);
        while (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$open, $start] = $match[0];
            $offset = $start + strlen($open);
            $name = strtolower($match[1][0] ?? '');
            if ($name === '') {
                return $html;
            }
            $end = $offset;
            $close = '';
            if (isset(self::OPAQUE[$name]) && !(($name === 'svg' || $name === 'math') && (isset($targets['*']) || str_ends_with($open, '/>')))) {
                if (preg_match('~</' . $name . '\s*>~i', $html, $closing, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                    return $html;
                }
                [$close, $end] = $closing[0];
                if ($name === 'template' && stripos(substr($html, $offset, $end - $offset), '<template') !== false) {
                    return $html;
                }
                $offset = $end + strlen($close);
            }
            if (!isset($targets[$name]) && !(isset($targets['*']) && $name[0] !== '/')) {
                continue;
            }
            $content = $close === '' ? '' : substr($html, $start + strlen($open), $end - $start - strlen($open));
            $value = $replace($name, $open, $content, $close, $start);
            if ($value !== $open . $content . $close) {
                $result .= substr($html, $copied, $start - $copied) . $value;
                $copied = $offset;
            }
        }
        $complete = preg_last_error() === PREG_NO_ERROR;
        return $copied !== 0 && $complete ? $result . substr($html, $copied) : $html;
    }

    /**
     * Return decoded attributes and optional byte offsets for lossless edits.
     * @param array<string, array{int, int, string}>|null $ranges
     * @return array<string, string>|null
     */
    public static function attributes(string $open, ?array &$ranges = null): ?array
    {
        $offset = strcspn($open, " \r\n\t\f>");
        $values = [];
        while (preg_match(self::ATTRIBUTE, $open, $match, 0, $offset) === 1) {
            $name = strtolower($match[1]);
            if (isset($values[$name])) {
                return null;
            }
            $value = $match[2] ?? '';
            $quote = ($value[0] ?? '') === "'" ? "'" : '"';
            if (($value[0] ?? '') === $quote) {
                $value = substr($value, 1, -1);
            }
            $values[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($ranges !== null) {
                $ranges[$name] = [$offset, strlen($match[0]), $quote];
            }
            $offset += strlen($match[0]);
        }
        return trim(substr($open, $offset), " \t\r\n\f/>") === '' ? $values : null;
    }

    public static function inlineScript(string $id, string $code): string
    {
        return function_exists('wp_get_inline_script_tag')
            ? wp_get_inline_script_tag($code, ['id' => $id])
            : '<script id="' . esc_attr($id) . '">' . $code . '</script>';
    }

    /** @param callable(DOMDocument): void $transform */
    public static function transform(string $html, callable $transform): string
    {
        if (!class_exists(DOMDocument::class)) {
            return $html;
        }
        $wasInternal = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $flags = LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
            if (!$document->loadHTML(self::PREFIX . $html, $flags)) {
                return $html;
            }
            $transform($document);
            $result = $document->saveHTML();
            if ($result === false) {
                return $html;
            }
            $prefix = strpos($result, self::PREFIX);
            return $prefix === false ? $result : substr_replace($result, '', $prefix, strlen(self::PREFIX));
        } finally {
            if (!$wasInternal) {
                libxml_clear_errors();
                libxml_use_internal_errors(false);
            }
        }
    }
}
