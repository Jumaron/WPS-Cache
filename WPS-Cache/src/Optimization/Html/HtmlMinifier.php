<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;

/** Preserve attributes, user-visible whitespace, raw text and framework markers. */
final readonly class HtmlMinifier implements HtmlProcessor
{
    private const MARKUP = <<<'REGEX'
~
    <(pre|textarea|script|style|template|noscript|title|svg|math|xmp|iframe|code)\b
    (?:[^<>"']++|"[^"]*"|'[^']*')*+>.*?(?:</\1\s*>|\z) (*SKIP)(*F)
    | <!--(?!\s*(?:\[|<!|/?(?:wp:|ko\b|esi\b|\$)|WPS\ Cache:|[\#!]|-->)).*?-->
    | <!--.*?--> (*SKIP)(*F)
    | (?<=</head>)\s++(?=<body\b) | (?<=</body>)\s++(?=</html>)
    | (?<=<html>)\s++(?=<head\b)
    | </?[a-z](?:[^<>"']++|"[^"]*"|'[^']*')*+> (*SKIP)(*F)
~isx
REGEX;

    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        if (empty($this->settings['html_minify']) || $html === '') {
            return $html;
        }
        // Avoid partial rewrites of nested template content.
        if (stripos($html, '<template') !== false && substr_count(strtolower($html), '<template') > 1) {
            return $html;
        }
        return preg_replace(self::MARKUP, '', $html) ?? $html;
    }
}
