<?php

declare(strict_types=1);

namespace WPSCache\Cache\Object;

use Memcached;
use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

/** Runtime health/purge adapter for the bundled Memcached object-cache drop-in. */
final class MemcachedObjectCache implements Module, Purgeable
{
    private ?Memcached $client = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    public function id(): string
    {
        return 'memcached';
    }

    public function boot(): void
    {
        // WordPress loads the persistent drop-in before normal plugins. This adapter
        // deliberately limits itself to diagnostics and namespace invalidation.
    }

    public function isSupported(): bool
    {
        return extension_loaded('memcached') && class_exists(Memcached::class);
    }

    public function isConnected(): bool
    {
        $client = $this->connection();
        if (!$client instanceof Memcached) {
            return false;
        }
        foreach ((array) $client->getVersion() as $version) {
            if (is_string($version) && $version !== '' && $version !== '255.255.255') {
                return true;
            }
        }
        return false;
    }

    public function purge(): void
    {
        if (defined('WP_Object_Cache::WPSC_BACKEND') && constant('WP_Object_Cache::WPSC_BACKEND') === 'memcached') {
            if (!wp_cache_flush()) {
                throw new \RuntimeException('Memcached namespace purge failed.');
            }
            return;
        }
        $client = $this->connection();
        if (!$client instanceof Memcached) {
            return;
        }
        $key = $this->scopedPrefix() . 'namespace-version';
        if ($client->increment($key, 1, 2) === false) {
            throw new \RuntimeException('Memcached namespace purge failed.');
        }
    }

    /** @return array<string, mixed> */
    public function stats(): array
    {
        $client = $this->connection();
        if (!$client instanceof Memcached) {
            return [];
        }
        $stats = (array) $client->getStats();
        $first = reset($stats);
        return is_array($first) ? $first : [];
    }

    private function connection(): ?Memcached
    {
        if ($this->client instanceof Memcached) {
            return $this->client;
        }
        if (!$this->isSupported()) {
            return null;
        }
        try {
            $persistentId = $this->settings->string('memcached_persistent_id');
            $client = $persistentId === '' ? new Memcached() : new Memcached($persistentId);
            $client->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
            if ($client->getServerList() === []) {
                $client->addServer($this->settings->string('memcached_host'), $this->settings->integer('memcached_port'));
            }
            $this->client = $client;
        } catch (Throwable) {
            return null;
        }
        return $this->client;
    }

    private function scopedPrefix(): string
    {
        $salt = match (true) {
            defined('WP_CACHE_KEY_SALT') => (string) WP_CACHE_KEY_SALT,
            defined('AUTH_KEY') => (string) AUTH_KEY,
            default => hash('sha256', (string) (defined('DB_NAME') ? DB_NAME : 'wps-cache')),
        };
        return $this->settings->string('memcached_prefix') . substr(hash('sha256', $salt), 0, 16) . ':';
    }
}
