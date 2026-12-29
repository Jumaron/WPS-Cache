<?php

declare(strict_types=1);

namespace WPSCache\Support;

use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;

abstract class AbstractFilesystemModule
{
    /** @var array<string, mixed> */
    protected readonly array $settings;

    /** @param Settings|array<string, mixed> $settings */
    public function __construct(Settings|array $settings)
    {
        $this->settings = $settings instanceof Settings ? $settings->all() : $settings;
    }

    protected function generateCacheKey(string $input): string
    {
        return hash('sha256', $input);
    }

    protected function logError(string $message, ?Throwable $exception = null): void
    {
        $context = $exception === null ? '' : ' [Exception: ' . $exception->getMessage() . ']';
        error_log(sprintf('[WPS-Cache] %s: %s%s', static::class, $message, $context));
    }

    protected function ensureDirectory(string $directory): bool
    {
        return is_dir($directory) || CacheDirectory::ensure($directory);
    }

    protected function atomicWrite(string $file, string $content): bool
    {
        return $this->ensureDirectory(dirname($file)) && AtomicFileWriter::cache($file, $content);
    }

    protected function recursiveDelete(string $directory): void
    {
        CacheDirectory::removeTree($directory);
    }
}
