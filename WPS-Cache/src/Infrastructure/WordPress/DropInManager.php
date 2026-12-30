<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\WriteAccess;

final readonly class DropInManager
{
    private const string PAGE = 'advanced-cache.php';
    private const string OBJECT = 'object-cache.php';
    private const array TEMPLATES = [
        'page' => 'advanced-cache-template.php',
        'redis' => 'object-cache.php',
        'memcached' => 'object-cache-memcached.php',
    ];

    // Unmarked Redis templates from 0.1.1–0.3.2. Only exact source matches qualify.
    private const array LEGACY_REDIS = [
        'ff6a8403283610d16c341d8c1c7bc6f54a518c2e82a8ec595440ae5d5250b412',
        '1fdf843f614f9b0e9991ede7167f58ecda8f1b90941af75b954c91f1ab9a421b',
    ];

    public function __construct(private string $templatesDirectory, private string $contentDirectory)
    {
    }

    public function installAdvancedCache(): bool
    {
        return $this->install('page', self::PAGE);
    }

    public function advancedCacheInstallationIssue(): ?string
    {
        return $this->installationIssue('page', self::PAGE);
    }

    public function installObjectCache(string $backend = 'redis'): bool
    {
        return $this->install($backend, self::OBJECT);
    }

    public function objectCacheInstallationIssue(string $backend): ?string
    {
        return $this->installationIssue($backend, self::OBJECT);
    }

    public function installedObjectCacheBackend(): ?string
    {
        return $this->owner(self::OBJECT);
    }

    /** Check the plugin even when its drop-in is disabled, missing or being updated. */
    public function objectCacheConflict(): ?ObjectCacheConflict
    {
        $plugins = (array) get_option('active_plugins', []);
        $network = is_multisite() ? (array) get_site_option('active_sitewide_plugins', []) : [];
        $active = static fn(string $plugin): bool => in_array($plugin, $plugins, true) || isset($network[$plugin]);
        if (defined('WP_REDIS_FILE') || $active('redis-cache/redis-cache.php')) {
            return ObjectCacheConflict::RedisPlugin;
        }
        if (defined('ObjectCachePro\\Version') || defined('RedisCachePro\\Version')
            || $active('object-cache-pro/object-cache-pro.php') || $active('redis-cache-pro/redis-cache-pro.php')) {
            return ObjectCacheConflict::ObjectCachePro;
        }

        // A page-cache module alone does not reserve object-cache.php.
        if ($active('litespeed-cache/litespeed-cache.php')) {
            $enabled = get_option('litespeed.conf.object', false);
            if (isset($network['litespeed-cache/litespeed-cache.php'])) {
                $enabled = get_site_option('litespeed.conf.object', $enabled);
            }
            if ((int) $enabled === 1) {
                return ObjectCacheConflict::LiteSpeed;
            }
        }
        if ($active('w3-total-cache/w3-total-cache.php') && class_exists(\W3TC\Dispatcher::class, false)
            && \W3TC\Dispatcher::config()->get_boolean('objectcache.enabled')) {
            return ObjectCacheConflict::W3Total;
        }

        $file = $this->contentDirectory . '/' . self::OBJECT;
        if (is_link($file)) {
            return ObjectCacheConflict::ForeignDropIn;
        }
        if (file_exists($file) && !$this->owns(self::OBJECT)) {
            $header = is_file($file) ? @file_get_contents($file, false, null, 0, 1024) : false;
            return is_string($header) && str_contains($header, 'Plugin Name: Redis Object Cache Drop-In')
                ? ObjectCacheConflict::RedisDropIn
                : ObjectCacheConflict::ForeignDropIn;
        }
        if (wp_using_ext_object_cache() && !defined('WP_Object_Cache::WPSC_BACKEND')) {
            return ObjectCacheConflict::ExternalRuntime;
        }
        return null;
    }

    public function removeAdvancedCache(): bool
    {
        return $this->removeOwned(self::PAGE);
    }

    public function removeObjectCache(): bool
    {
        return $this->removeOwned(self::OBJECT);
    }

    public function removeAllOwned(): void
    {
        $this->removeAdvancedCache();
        $this->removeObjectCache();
    }

    public function owns(string $filename): bool
    {
        return $this->owner($filename) !== null;
    }

    private function owner(string $filename): ?string
    {
        if ($filename !== self::PAGE && $filename !== self::OBJECT) {
            return null;
        }
        $file = $this->contentDirectory . '/' . $filename;
        if (!is_file($file) || is_link($file)) {
            return null;
        }

        $header = @file_get_contents($file, false, null, 0, 1024);
        if (!is_string($header)) {
            return null;
        }
        if (preg_match('~^\s*<\?php\s*(?://|/\*+\s*\*?)\s*WPS[- ]Cache\b([^\r\n]*)~i', $header, $match)) {
            if ($filename === self::PAGE) {
                return 'page';
            }
            return stripos($match[1], 'memcached') !== false ? 'memcached' : 'redis';
        }

        if ($filename === self::OBJECT && str_contains($header, '$wpscObjectConfig')) {
            $source = @file_get_contents($file);
            if (is_string($source) && in_array(hash('sha256', str_replace("\r\n", "\n", $source)), self::LEGACY_REDIS, true)) {
                return 'redis';
            }
        }
        return null;
    }

    private function installationIssue(string $type, string $filename): ?string
    {
        if (!isset(self::TEMPLATES[$type]) || ($type === 'page' && $filename !== self::PAGE)) {
            return 'The requested object-cache backend is invalid.';
        }
        if ($filename === self::OBJECT && ($conflict = $this->objectCacheConflict()) !== null) {
            return $conflict->message();
        }

        $source = $this->templatesDirectory . '/' . self::TEMPLATES[$type];
        $header = is_file($source) ? @file_get_contents($source, false, null, 0, 64) : false;
        if (!is_string($header) || strlen($header) < 16 || !str_starts_with(ltrim($header), '<?php')) {
            return 'The bundled ' . ($type === 'page' ? 'page-cache' : ucfirst($type)) . ' drop-in is missing or unreadable.';
        }
        if (!is_dir($this->contentDirectory) || !WriteAccess::allows($this->contentDirectory)) {
            return 'The WordPress content directory is not writable.';
        }
        $target = $this->contentDirectory . '/' . $filename;
        if (is_link($target) || (file_exists($target) && !$this->owns($filename))) {
            return "Another plugin owns {$filename}. It will not be replaced.";
        }
        if (is_file($target) && !WriteAccess::allows($target)) {
            return "The existing {$filename} file is not writable.";
        }
        return null;
    }

    private function install(string $type, string $filename): bool
    {
        if ($this->installationIssue($type, $filename) !== null) {
            return false;
        }

        $content = @file_get_contents($this->templatesDirectory . '/' . self::TEMPLATES[$type]);
        if (!is_string($content) || !str_starts_with(ltrim($content), '<?php')) {
            return false;
        }

        $target = $this->contentDirectory . '/' . $filename;
        if (is_file($target) && @file_get_contents($target) === $content) {
            return true;
        }
        return AtomicFileWriter::replace($target, $content, 0644);
    }

    private function removeOwned(string $filename): bool
    {
        $file = $this->contentDirectory . '/' . $filename;
        if (!file_exists($file)) {
            return !is_link($file);
        }
        if (!$this->owns($filename) || !@unlink($file)) {
            return false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        return true;
    }
}
