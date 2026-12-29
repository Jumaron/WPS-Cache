<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

/** Preserve references when moving stylesheets into a different directory. */
final class StylesheetUrls
{
    // Match a complete location before skipping unrelated quoted strings and comments.
    private const REFERENCE = <<<'REGEX'
~
    (?<prefix> (?<function>(?<![\w-])url\(\s*) | @import\s*(?=["']) )
    (?<value> "(?:[^"\\]++|\\.)*+" | '(?:[^'\\]++|\\.)*+' | [^"'()\s\\]++ )
    (?(function)(?=\s*\)))
    | /\*.*?\*/ (*SKIP)(*F)
    | "(?:[^"\\]++|\\.)*+" (*SKIP)(*F)
    | '(?:[^'\\]++|\\.)*+' (*SKIP)(*F)
~isx
REGEX;

    public static function rebase(string $css, string $source): string
    {
        return self::rewrite($css, $source) ?? $css;
    }

    private static function rewrite(string $css, string $source): ?string
    {
        if (stripos($css, 'url(') === false && stripos($css, '@import') === false) {
            return $css;
        }
        $source = substr($source, 0, strcspn($source, '?#'));
        $lastSlash = strrpos($source, '/');
        if ($lastSlash === false) {
            return $css;
        }
        $directory = substr($source, 0, $lastSlash + 1);
        $origin = preg_match('~^(?:https?:)?//[^/]+~i', $source, $parts) ? $parts[0] : '';
        $remaining = 2 * 1024 * 1024;

        $result = preg_replace_callback(self::REFERENCE, static function (array $match) use ($directory, $source, $origin, &$remaining): string {
            $value = $match['value'];
            $quote = $value[0] === '"' || $value[0] === "'" ? $value[0] : '';
            $url = $quote === '' ? $value : substr($value, 1, -1);
            if ($url === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $url)) {
                return $match[0];
            }
            $base = match ($url[0]) {
                '?' => $source,
                '/' => $origin,
                default => $directory,
            };
            $remaining -= strlen($base);
            if ($remaining < 0) {
                return $match[0];
            }
            return $match['prefix'] . $quote . $base . $url . $quote;
        }, $css);
        return $remaining >= 0 ? $result : null;
    }

    /** Leave location-sensitive or unsupported styles at their original URL. */
    public static function relocate(string $css, string $source): ?string
    {
        if (strpbrk($source, " \t\r\n\"'()\\") !== false
            || preg_match('~sourceMappingURL\s*=|@charset\s+"(?!utf-8")|(?:image-set|image|src)\(|url\([^)]*\\\\|@import\s*/\*~i', $css) !== 0) {
            return null;
        }
        return self::rewrite($css, $source);
    }
}
