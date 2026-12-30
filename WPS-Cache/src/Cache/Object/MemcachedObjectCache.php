<?php

declare(strict_types=1);

namespace WPSCache\Cache\Object;

use Memcached;
use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Infrastructure\WordPress\ObjectCacheConfig;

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
        if (!$client->set($key, bin2hex(random_bytes(8)), 0)) {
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
            $host = $this->settings->string('memcached_host');
            $port = $this->settings->integer('memcached_port');
            $client = $persistentId === '' ? new Memcached() : new Memcached("wpsc:$persistentId:$host:$port");
            if (defined('Memcached::OPT_TCP_NODELAY') && !$client->getOption(Memcached::OPT_TCP_NODELAY)) {
                $client->setOption(Memcached::OPT_TCP_NODELAY, true);
            }
            if ($client->getServerList() === []) {
                $client->setOption(Memcached::OPT_BINARY_PROTOCOL, true);
                $client->setOption(Memcached::OPT_CONNECT_TIMEOUT, 750);
                $client->setOption(Memcached::OPT_POLL_TIMEOUT, 750);
                $client->setOption(Memcached::OPT_RETRY_TIMEOUT, 1);
                if (!$client->addServer($host, $port)) {
                    return null;
                }
            }
            $this->client = $client;
        } catch (Throwable) {
            return null;
        }
        return $this->client;
    }

    private function scopedPrefix(): string
    {
        global $table_prefix;
        // Keep this scope identical to the standalone drop-in.
        $salt = defined('AUTH_KEY') && AUTH_KEY !== '' ? (string) AUTH_KEY
            : (defined('WP_CACHE_KEY_SALT') ? (string) WP_CACHE_KEY_SALT : (defined('DB_PASSWORD') ? (string) DB_PASSWORD : ''));
        $scope = ($table_prefix ?? 'wp_') . "\0" . (defined('DB_NAME') ? DB_NAME : '')
            . "\0" . (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '') . "\0" . $salt;
        $runtime = new ObjectCacheConfig(WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php');
        $generation = $runtime->generation($this->settings);
        if ($generation !== null) {
            $scope .= "\0" . $generation;
        }
        return $this->settings->string('memcached_prefix') . substr(hash('sha256', $scope), 0, 16) . ':';
    }
}
