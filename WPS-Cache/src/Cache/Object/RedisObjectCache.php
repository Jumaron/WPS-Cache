<?php

declare(strict_types=1);

namespace WPSCache\Cache\Object;

use Redis;
use RedisException;
use SensitiveParameter;
use Throwable;
use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

/** Runtime diagnostics and signed Redis values. The object drop-in handles normal page traffic. */
final class RedisObjectCache implements Module, Purgeable
{
    private const string GROUP = 'wpsc-runtime';
    private ?Redis $redis = null;
    private ?string $connectionError = null;
    private ?string $salt = null;
    private ?string $namespace = null;
    private readonly string $host;

    public function __construct(
        Settings|array $settings,
        string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly int $db = 0,
        private readonly float $timeout = 1.0,
        private readonly float $readTimeout = 1.0,
        #[SensitiveParameter] private readonly string $password = '',
        private readonly string $prefix = 'wpsc:',
    ) {
        $tls = $settings instanceof Settings ? $settings->enabled('redis_tls') : !empty($settings['redis_tls']);
        $scheme = defined('WP_REDIS_SCHEME') ? (string) WP_REDIS_SCHEME : ($tls ? 'tls' : 'tcp');
        $this->host = $scheme === 'tls' && !str_starts_with($host, 'tls://') ? 'tls://' . $host : $host;
    }

    public function id(): string
    {
        return 'redis';
    }

    public function boot(): void
    {
        // Connect only for explicit reads, writes, diagnostics or invalidation.
    }

    public function isSupported(): bool
    {
        return extension_loaded('redis') && class_exists(Redis::class);
    }

    public function getConnection(): ?Redis
    {
        if ($this->redis !== null) {
            try {
                if ($this->redis->ping() !== false) {
                    return $this->redis;
                }
            } catch (RedisException) {
                // Reopen a dropped diagnostics connection once.
            }
            $this->redis = null;
        }
        return $this->connection();
    }

    public function getConnectionError(): ?string
    {
        return $this->connectionError;
    }

    private function connection(): ?Redis
    {
        if ($this->redis !== null || $this->connectionError !== null || !$this->isSupported()
            || (defined('WP_REDIS_DISABLED') && WP_REDIS_DISABLED)) {
            return $this->redis;
        }

        try {
            $client = new Redis();
            $socket = defined('WP_REDIS_SCHEME') && WP_REDIS_SCHEME === 'unix' && defined('WP_REDIS_PATH')
                ? (string) WP_REDIS_PATH : null;
            if (!$client->connect($socket ?? $this->host, $socket !== null ? 0 : $this->port, $this->timeout)) {
                throw new RedisException('Unable to connect to Redis server.');
            }
            if ($this->readTimeout > 0) {
                $client->setOption(Redis::OPT_READ_TIMEOUT, $this->readTimeout);
            }
            if ($this->password !== '' && !$client->auth($this->password)) {
                throw new RedisException('Redis authentication failed.');
            }
            if ($this->db !== 0 && !$client->select($this->db)) {
                throw new RedisException('Redis DB selection failed.');
            }

            if (!$client->setOption(Redis::OPT_PREFIX, $this->scopedPrefix())) {
                throw new RedisException('Redis namespace setup failed.');
            }
            if (defined('Redis::COMPRESSION_ZSTD') && extension_loaded('zstd')) {
                $client->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_ZSTD);
                $client->setOption(Redis::OPT_COMPRESSION_LEVEL, 3);
            } elseif (defined('Redis::COMPRESSION_LZ4') && extension_loaded('lz4')) {
                $client->setOption(Redis::OPT_COMPRESSION, Redis::COMPRESSION_LZ4);
            }
            return $this->redis = $client;
        } catch (Throwable $exception) {
            $this->connectionError = $this->redact($exception->getMessage());
            error_log('[WPS-Cache] Redis connection failed: ' . $this->connectionError);
            return null;
        }
    }

    private function redact(string $message): string
    {
        if ($this->password !== '') {
            $message = str_replace($this->password, '******', $message);
        }
        return (string) preg_replace('~(rediss?|tls)://[^@]+@~i', '$1://***@', $message);
    }

    private function usesDropIn(): bool
    {
        return defined('WP_Object_Cache::WPSC_BACKEND') && constant('WP_Object_Cache::WPSC_BACKEND') === 'redis';
    }

    public function get(string $key): mixed
    {
        // Use the active drop-in's client, cache namespace and invalidation policy.
        if ($this->usesDropIn()) {
            $value = wp_cache_get($key, self::GROUP, false, $found);
            return $found ? $value : null;
        }

        try {
            $encoded = $this->connection()?->get($key);
            if (!is_string($encoded) || strlen($encoded) < 68 || $encoded[1] !== ':' || $encoded[66] !== ':') {
                return null;
            }

            $payload = substr($encoded, 67);
            if (!hash_equals(hash_hmac('sha256', $payload, $this->signingKey()), substr($encoded, 2, 64))) {
                return null;
            }

            return match ($encoded[0]) {
                'S' => @unserialize($payload),
                'I' => function_exists('igbinary_unserialize') ? @igbinary_unserialize($payload) : null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    public function set(string $key, mixed $value, int $ttl = 3600): void
    {
        if ($this->usesDropIn()) {
            wp_cache_set($key, $value, self::GROUP, $ttl);
            return;
        }

        $redis = $this->connection();
        if ($redis === null) {
            return;
        }

        try {
            $binary = function_exists('igbinary_serialize');
            $payload = $binary ? igbinary_serialize($value) : serialize($value);
            if (!is_string($payload)) {
                return;
            }
            $encoded = ($binary ? 'I:' : 'S:') . hash_hmac('sha256', $payload, $this->signingKey()) . ':' . $payload;
            if ($ttl > 0) {
                $redis->setex($key, $ttl, $encoded);
            } else {
                $redis->set($key, $encoded);
            }
        } catch (Throwable $exception) {
            error_log('[WPS-Cache] Redis write failed: ' . $this->redact($exception->getMessage()));
        }
    }

    public function delete(string $key): void
    {
        if ($this->usesDropIn()) {
            wp_cache_delete($key, self::GROUP);
            return;
        }

        $redis = $this->connection();
        if ($redis === null) {
            return;
        }
        try {
            $this->removeKeys($redis, [$key]);
        } catch (RedisException $exception) {
            error_log('[WPS-Cache] Redis delete failed: ' . $this->redact($exception->getMessage()));
        }
    }

    public function purge(): void
    {
        if ($this->usesDropIn()) {
            if (!wp_cache_flush()) {
                throw new \RuntimeException('Redis namespace purge failed.');
            }
            return;
        }

        // Without an explicit namespace there is no safe way to purge a shared database.
        if ($this->prefix === '') {
            throw new \RuntimeException('A Redis prefix is required for selective purging.');
        }

        $redis = $this->connection();
        if ($redis === null) {
            return;
        }

        try {
            // SCAN returns physical keys. Clear OPT_PREFIX so DEL/UNLINK cannot double-prefix.
            if (!$redis->setOption(Redis::OPT_PREFIX, '')) {
                throw new RedisException('Unable to isolate Redis purge.');
            }
            $cursor = null;
            $match = addcslashes($this->scopedPrefix(), '\\*?[]') . '*';
            do {
                $keys = $redis->scan($cursor, $match, 250);
                if (is_array($keys) && $keys !== []) {
                    $this->removeKeys($redis, $keys);
                }
            } while ($cursor);
        } catch (RedisException $exception) {
            throw new \RuntimeException('Redis purge failed: ' . $this->redact($exception->getMessage()));
        } finally {
            if (!$redis->setOption(Redis::OPT_PREFIX, $this->scopedPrefix())) {
                $this->redis = null;
            }
        }
    }

    /** A runtime-only adapter must never scan an entire host-supplied prefix. */
    private function scopedPrefix(): string
    {
        global $table_prefix;
        if ($this->namespace === null) {
            $scope = ($table_prefix ?? 'wp_') . "\0" . (defined('DB_NAME') ? DB_NAME : '')
                . "\0" . (defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '') . "\0" . $this->signingKey();
            $this->namespace = $this->prefix . 'wpsc-runtime-v2:' . substr(hash('sha256', $scope), 0, 24) . ':';
        }
        return $this->namespace;
    }

    /** @param list<string> $keys */
    private function removeKeys(Redis $redis, array $keys): void
    {
        // The extension version cannot tell us whether the server supports UNLINK.
        try {
            if ($redis->unlink($keys) !== false) {
                return;
            }
        } catch (RedisException) {
            // Older Redis servers still support DEL.
        }
        if ($redis->del($keys) === false) {
            throw new RedisException('Redis delete failed.');
        }
    }

    private function signingKey(): string
    {
        if ($this->salt !== null) {
            return $this->salt;
        }

        foreach ([
            'WP_REDIS_SIGNING_KEY', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY',
            'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'WP_CACHE_KEY_SALT',
        ] as $name) {
            if (defined($name) && constant($name) !== '') {
                return $this->salt = (string) constant($name);
            }
        }

        if (function_exists('wp_salt')) {
            return $this->salt = wp_salt('auth');
        }

        $secret = (defined('DB_NAME') ? DB_NAME : '') . (defined('DB_USER') ? DB_USER : '')
            . (defined('DB_PASSWORD') ? DB_PASSWORD : '') . ($_SERVER['DOCUMENT_ROOT'] ?? '') . __FILE__;
        return $this->salt = hash('sha256', $secret);
    }
}
