<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Infrastructure\Filesystem\WriteAccess;
use WPSCache\Optimization\OptimizationMode;
use WPSCache\Support\AbstractFilesystemModule;

/** Shared queue, exclusion and filesystem policy for CSS and JavaScript. */
abstract class AssetMinifier extends AbstractFilesystemModule implements Module, Purgeable
{
    private const MAX_FILE_SIZE = 1024 * 1024;

    private readonly string $directory;
    private readonly ?string $exclusionPattern;
    /** @var array<string, true> */
    private array $excludedHandles = [];
    private bool $booted = false;

    public function __construct(Settings|array $settings)
    {
        parent::__construct($settings);
        $type = $this->id();
        $this->directory = WPSC_CACHE_DIR . $type . '/';
        $patterns = [];
        foreach ((array) ($this->settings["excluded_{$type}_minify"] ?? []) as $rule) {
            if (!is_string($rule) || trim($rule) === '') {
                continue;
            }
            $rule = trim($rule);
            $this->excludedHandles[$rule] = true;
            $patterns[$rule] = str_replace(['\*', '\?'], ['.*', '.'], preg_quote($rule, '~'));
        }
        $this->exclusionPattern = $patterns === [] ? null : '~^(?:' . implode('|', $patterns) . ')$~iD';
    }

    abstract protected function minify(string $source): string;

    abstract protected function registerQueueHook(): void;

    public function boot(): void
    {
        if ($this->booted || empty($this->settings[$this->id() . '_minify']) || is_admin() || !OptimizationMode::allows($this->settings)) {
            return;
        }
        $this->registerQueueHook();
        $this->booted = true;
    }

    public function isConnected(): bool
    {
        return is_dir($this->directory) && WriteAccess::allows($this->directory);
    }

    public function get(string $key): mixed
    {
        $file = $this->cacheFile($key);
        $contents = @file_get_contents($file);
        return $contents === false ? null : $contents;
    }

    public function set(string $key, mixed $value, int $ttl = 3600): void
    {
        if (is_string($value) && trim($value) !== '') {
            $this->atomicWrite($this->cacheFile($key), $value);
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->cacheFile($key));
    }

    public function purge(): void
    {
        $this->recursiveDelete($this->directory);
    }

    private function cacheFile(string $key): string
    {
        if (strpbrk($key, "/\\:\0") !== false) {
            $key = $this->generateCacheKey($key);
        }
        return $this->directory . $key . '.' . $this->id();
    }

    protected function processQueue(?object $registry): void
    {
        if (empty($registry->queue)) {
            return;
        }
        $paths = new LocalAssetPath();
        $type = $this->id();
        $baseUrl = content_url('/cache/wps-cache/' . $type . '/');
        foreach ($registry->queue as $handle) {
            $item = $registry->registered[$handle] ?? null;
            $src = $item->src ?? null;
            if (!is_string($src) || $src === '' || isset($this->excludedHandles[$handle])
                || str_contains($src, '.min.' . $type) || $this->excluded($src)) {
                continue;
            }
            try {
                $path = $paths->resolve($src, $type);
                if ($path === null) {
                    continue;
                }
                $file = $this->minifiedFile($path, $src);
                if ($file !== null) {
                    $item->src = $baseUrl . basename($file);
                    $item->ver = (string) @filemtime($file);
                }
            } catch (Throwable $error) {
                $this->logError('Unable to minify ' . $handle, $error);
            }
        }
    }

    private function excluded(string $source): bool
    {
        return $this->exclusionPattern !== null && (
            preg_match($this->exclusionPattern, $source) === 1 ||
            preg_match($this->exclusionPattern, basename((string) parse_url($source, PHP_URL_PATH))) === 1
        );
    }

    private function minifiedFile(string $path, string $source): ?string
    {
        $stat = @stat($path);
        if (!$stat || $stat['size'] <= 0 || $stat['size'] > self::MAX_FILE_SIZE) {
            return null;
        }
        $url = substr($source, 0, strcspn($source, '?#'));
        $key = $this->generateCacheKey(implode('|', [$path, $url, $stat['mtime'], $stat['size']]));
        $file = $this->cacheFile($key);
        if (is_file($file)) {
            return $file;
        }
        $contents = @file_get_contents($path);
        if ($contents === false || $contents === '') {
            return null;
        }
        $minified = $this->minify($contents);
        if ($this->id() === 'css') {
            $minified = StylesheetUrls::rebase($minified, $source);
        }
        return trim($minified) !== '' && $this->atomicWrite($file, $minified) ? $file : null;
    }
}
