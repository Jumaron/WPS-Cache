<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Filesystem;

/** PHP can misreport access under a restricted Windows token. Probe only on that path. */
final class WriteAccess
{
    public static function allows(string $path): bool
    {
        if (is_writable($path)) {
            return true;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        if (is_file($path)) {
            $handle = @fopen($path, 'r+b');
            return $handle !== false && fclose($handle);
        }
        if (!is_dir($path)) {
            return false;
        }

        $probe = rtrim($path, '/\\') . '/.wpsc-' . bin2hex(random_bytes(8));
        $handle = @fopen($probe, 'xb');
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        return @unlink($probe);
    }

    /** Check the nearest existing parent when a new configuration directory is planned. */
    public static function canReplace(string $file): bool
    {
        if (is_link($file) || (file_exists($file) && (!is_file($file) || !self::allows($file)))) {
            return false;
        }

        $directory = dirname($file);
        while (!is_dir($directory)) {
            $parent = dirname($directory);
            if ($parent === $directory || file_exists($directory)) {
                return false;
            }
            $directory = $parent;
        }

        return self::allows($directory);
    }
}
