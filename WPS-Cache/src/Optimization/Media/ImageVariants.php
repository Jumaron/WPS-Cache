<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

/** Delivery only needs a small manifest and file metadata, never a codec or a content hash. */
final class ImageVariants
{
    public const STATE = '.wps-image.json';
    public const SUFFIXES = ['webp' => '.webp', 'avif' => '.avif', 'lqip' => '.wps-lqip.jpg'];

    /** @return array<string, string> */
    public static function generatedFiles(string $file): array
    {
        $path = $file . self::STATE;
        if (!is_file($path) || is_link($path)) {
            return [];
        }
        $state = json_decode((string) @file_get_contents($path, false, null, 0, 4096), true, 6);
        if (($state['wpsc'] ?? null) !== 1 || empty($state['variants']) || !self::matches($file, $state['source'] ?? null)) {
            return [];
        }
        $files = [];
        foreach (self::SUFFIXES as $format => $suffix) {
            if (isset($state['variants'][$format]) && self::matches($file . $suffix, $state['variants'][$format])) {
                $files[$format] = $file . $suffix;
            }
        }
        return $files;
    }

    private static function matches(string $file, mixed $entry): bool
    {
        return is_array($entry) && ($entry['size'] ?? 0) > 0 && is_file($file) && !is_link($file)
            && @filesize($file) === $entry['size'] && @filemtime($file) === ($entry['mtime'] ?? null);
    }
}
