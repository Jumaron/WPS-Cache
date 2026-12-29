<?php

declare(strict_types=1);

namespace WPSCache\Integration\Media;

/** Resolve an ordinary local upload before sending bytes to a provider. */
final class UploadFile
{
    /** @return array{path:string, key:string}|null */
    public static function resolve(string $file): ?array
    {
        if ($file === '' || str_contains($file, '://') || str_contains($file, "\0") || is_link($file)) {
            return null;
        }
        $uploads = wp_get_upload_dir();
        $base = !empty($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $real = realpath($file);
        if ($base === false || $real === false || !is_file($real)) {
            return null;
        }
        $prefix = rtrim($base, '/\\') . DIRECTORY_SEPARATOR;
        if (!str_starts_with($real, $prefix)) {
            return null;
        }
        return ['path' => $real, 'key' => str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($prefix)))];
    }
}
