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

        // Create a sibling exclusively and keep the original handle for the
        // write. No second open or fallback to a different temporary volume.
        $temporary = $directory . DIRECTORY_SEPARATOR . '.wpsc-' . bin2hex(random_bytes(12)) . '.tmp';
        $stream = @fopen($temporary, 'xb');
        if ($stream === false) {
            return false;
        }
        try {
            // Configuration and private snapshots must be restricted before
            // writing any bytes, including when the final file is public.
            if ($verify && !@chmod($temporary, 0600)) {
                return false;
            }
            if (@fwrite($stream, $content) !== strlen($content) || !@fclose($stream)) {
                return false;
            }
            if ($verify && @file_get_contents($temporary) !== $content) {
                return false;
            }

            $permissions = $mode === null && is_file($file) ? @fileperms($file) : false;
            $targetMode = $mode ?? ($permissions === false ? 0644 : $permissions & 0777);
            if ((!$verify || $targetMode !== 0600) && !@chmod($temporary, $targetMode)) {
                return false;
            }
            if (!@rename($temporary, $file)) {
                return false;
            }
            $temporary = null;
            if ($verify && function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            return true;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }
}
