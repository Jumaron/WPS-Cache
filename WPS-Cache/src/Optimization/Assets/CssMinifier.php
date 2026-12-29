<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

final class CssMinifier extends AssetMinifier
{
    /** Quoted strings, escaped identifiers and unquoted URL tokens are opaque. */
    private const TOKENS = <<<'REGEX'
~
    "(?:[^"\\]++|\\.)*+" (*SKIP)(*F)
    | '(?:[^'\\]++|\\.)*+' (*SKIP)(*F)
    | \\(?:[0-9a-f]{1,6}(?:\r\n|[ \t\r\n\f])?|.) (*SKIP)(*F)
    | url\([^"'()\\]*+\) (*SKIP)(*F)
    | /\*.*?\*/ | [ \t\r\n\f]++ | ["'] | /\*
~isx
REGEX;

    public function id(): string
    {
        return 'css';
    }

    protected function registerQueueHook(): void
    {
        add_action('wp_enqueue_scripts', function (): void {
            add_filter('style_loader_src', function (mixed $source, string $handle): mixed {
                global $wp_styles;
                return $this->optimizedSource($wp_styles, $source, $handle);
            }, 9, 2);
        }, 100);
    }

    public function processStyles(): void
    {
        global $wp_styles;
        $this->processQueue($wp_styles);
    }

    protected function minify(string $css): string
    {
        $custom = str_contains($css, '--');
        $result = '';
        $offset = 0;
        while (preg_match(self::TOKENS, $css, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$token, $start] = $match[0];
            $result .= substr($css, $offset, $start - $offset);
            $offset = $start + strlen($token);
            $previous = $start > 0 ? $css[$start - 1] : '';
            $next = $css[$offset] ?? '';
            if ($token === '"' || $token === "'" || $token === '/*') {
                return $css;
            }
            if ($token[0] === '/') {
                if ($token[2] === '!' || preg_match('/@(?:license|preserve)\b/i', $token)) {
                    $result .= $token;
                } elseif (!str_contains(" \t\r\n\f{};,", $previous) && !str_contains(" \t\r\n\f{};,", $next)) {
                    // A comment can separate tokens without adding a descendant combinator.
                    $result .= '/**/';
                }
                continue;
            }
            // Keep descendant selectors, math operators, media conditions and typed zeroes intact.
            if (($custom && ($previous === ':' || $next === ';' || $next === '}'))
                || ($start >= 2 && $css[$start - 2] === '\\')
                || (!str_contains('{};,:', $previous) && !str_contains('{};,', $next))) {
                $result .= ' ';
            }
        }
        return preg_last_error() === PREG_NO_ERROR && $offset !== 0 ? $result . substr($css, $offset) : $css;
    }
}
