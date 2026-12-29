<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Contracts\HtmlProcessor;

/** Conservative HTML minification that preserves raw-text and preformatted nodes. */
final readonly class HtmlMinifier implements HtmlProcessor
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function process(string $html): string
    {
        if (empty($this->settings['html_minify'])) {
            return $html;
        }
        // A single scan skips raw text without placeholders or restoring
        // content from user-controlled marker strings.
        $pattern = <<<'REGEX'
~<(pre|textarea|script|style|template)\b[^>]*>.*?</\1\s*>(*SKIP)(*F)|<!--(?!\[if|\s*WPS Cache:).*?-->|(?<=>)\s+(?=<)|(?<spaces>[ \t]{2,})~is
REGEX;
        $result = preg_replace_callback($pattern, static function (array $match): string {
            return isset($match['spaces']) ? ' ' : '';
        }, $html);
        return $result === null ? $html : trim($result);
    }
}
