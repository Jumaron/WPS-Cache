<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

/** Preserve references when moving stylesheets into a different directory. */
final class StylesheetUrls
{
    public static function rebase(string $css, string $source): string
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

        return preg_replace_callback(
            '~(\burl\(\s*|@import\s+)(["\']?)(?![a-z][a-z0-9+.-]*:|[/#])([^"\'()\s]+)\2~i',
            static fn(array $match): string => $match[1] . $match[2] . $directory . $match[3] . $match[2],
            $css,
        ) ?? $css;
    }
}
