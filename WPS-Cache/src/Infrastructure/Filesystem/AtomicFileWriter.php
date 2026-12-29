<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Filesystem;

/** Publish one complete file by renaming a sibling. A failed rename leaves the original intact. */
final class AtomicFileWriter
{
    public static function replace(string $file, string $content, ?int $mode = null): bool
    {
        return self::publish($file, $content, $mode, true);
    }

    /** Regenerable assets only. Check the write length without reading the whole asset back. */
    public static function cache(string $file, string $content): bool
    {
        return self::publish($file, $content, 0644, false);
    }

    private static function publish(string $file, string $content, ?int $mode, bool $verify): bool
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return false;
        }
        if (is_link($file) || (file_exists($file) && (!is_file($file) || !WriteAccess::allows($file)))) {
            return false;
        }

        // tempnam can silently fall back to a different filesystem. Never publish across volumes.
        $temporary = @tempnam($directory, 'wpsc_');
        if ($temporary === false) {
            return false;
        }
        try {
            if (dirname($temporary) !== realpath($directory)) {
                return false;
            }
            if (@file_put_contents($temporary, $content) !== strlen($content)) {
                return false;
            }
            if ($verify && @file_get_contents($temporary) !== $content) {
                return false;
            }

            $permissions = $mode === null && is_file($file) ? @fileperms($file) : false;
            $targetMode = $mode ?? ($permissions === false ? 0644 : $permissions & 0777);
            if (!@chmod($temporary, $targetMode) || !@rename($temporary, $file)) {
                return false;
            }
            $temporary = null;
            if ($verify && function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            return true;
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }
}
