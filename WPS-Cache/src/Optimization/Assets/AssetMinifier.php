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
    /** @var list<string> */
    private readonly array $exclusions;
    private ?LocalAssetPath $paths = null;
    private ?string $baseUrl = null;
    private bool $booted = false;

    public function __construct(Settings|array $settings)
    {
        parent::__construct($settings);
        $type = $this->id();
        $this->directory = WPSC_CACHE_DIR . $type . '/';
        $this->exclusions = LocalAssetPath::exclusions($this->settings, $type);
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
        $contents = is_link($file) ? false : @file_get_contents($file);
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
        $file = $this->cacheFile($key);
        @unlink($file);
        @unlink($file . '.skip');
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

    /** Retain explicit bulk processing for callers that manage their own queue. */
    protected function processQueue(?object $registry): void
    {
        foreach ($registry->queue ?? [] as $handle) {
            $item = $registry->registered[$handle] ?? null;
            if (is_string($item->src ?? null)) {
                $item->src = $this->optimizedSource($registry, $item->src, (string) $handle);
            }
        }
    }

    /** Let WordPress resolve aliases, inline styles, translations and dependency-only handles first. */
    protected function optimizedSource(?object $registry, mixed $source, string $handle): mixed
    {
        $type = $this->id();
        $item = $registry->registered[$handle] ?? null;
        if (!is_string($source) || $source === '' || !$item || isset($registry->args[$handle])
            || !empty($item->extra['integrity']) || !empty($item->extra['rtl']) || !empty($item->extra['conditional'])
            || stripos($source, '.min.' . $type) !== false || str_contains($source, '/cache/wps-cache/')
            || LocalAssetPath::excluded($handle, $source, $this->exclusions)) {
            return $source;
        }
        try {
            $this->paths ??= new LocalAssetPath();
            $path = $this->paths->resolve($source, $type);
            if ($path !== null) {
                $file = $this->minifiedFile($path, $source, $item->ver ?? null);
                if ($file !== null) {
                    $this->baseUrl ??= content_url('/cache/wps-cache/' . $type . '/');
                    return $this->baseUrl . basename($file);
                }
            }
        } catch (Throwable $error) {
            $this->logError('Unable to minify ' . $handle, $error);
        }
        return $source;
    }

    /** Use the same transformation on a cold bundle without writing individual copies. */
    final public function compact(string $contents): string
    {
        if (strlen($contents) > self::MAX_FILE_SIZE) {
            return $contents;
        }
        $result = $this->minify($contents);
        return strlen($result) < strlen($contents) && trim($result) !== '' ? $result : $contents;
    }

    private function minifiedFile(string $path, string $source, mixed $version): ?string
    {
        $stat = @stat($path);
        if (!$stat || $stat['size'] <= 0 || $stat['size'] > self::MAX_FILE_SIZE) {
            return null;
        }
        $key = $this->generateCacheKey(serialize([
            WPSC_VERSION, $path, $source, $version, $stat['mtime'], $stat['size'], $stat['ctime'], $stat['ino'],
        ]));
        $file = $this->cacheFile($key);
        if (is_file($file) && !is_link($file) && @filesize($file) > 0) {
            return $file;
        }
        if (is_file($file . '.skip')) {
            return null;
        }
        $contents = LocalAssetPath::read($path, $stat['size']);
        if ($contents === null) {
            return null;
        }
        $css = $this->id() === 'css';
        $canMove = $css ? stripos($contents, 'sourceMappingURL') === false : JsMinifier::canMove($contents);
        $minified = $canMove ? $this->compact($contents) : $contents;
        if ($css && $minified !== $contents) {
            $minified = StylesheetUrls::relocate($minified, $source);
        }
        if ($minified === null || $minified === $contents) {
            // Remember a deterministic fallback without publishing a duplicate asset.
            $this->atomicWrite($file . '.skip', '1');
            return null;
        }
        return $this->atomicWrite($file, $minified) ? $file : null;
    }
}
