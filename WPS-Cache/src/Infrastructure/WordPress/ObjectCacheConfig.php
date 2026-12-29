<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\WordPress;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;

/** Writes the object-cache drop-in's early connection configuration. */
final readonly class ObjectCacheConfig
{
    public function __construct(private string $file)
    {
    }

    public function write(Settings $settings): bool
    {
        if ($this->matches($settings)) {
            return true;
        }
        // A server we used earlier may still hold WordPress options and posts
        // from before the switch. Fence off its old keys, including late writes.
        $content = $this->content($settings, bin2hex(random_bytes(16)));
        return AtomicFileWriter::replace($this->file, $content, 0600);
    }

    public function matches(Settings $settings): bool
    {
        return $this->generation($settings) !== null;
    }

    /** Compare the whole generated file without executing it during preflight. */
    public function generation(Settings $settings): ?string
    {
        if (!is_file($this->file) || is_link($this->file)) {
            return null;
        }
        $raw = @file_get_contents($this->file);
        if (!is_string($raw) || !preg_match("/'generation' => '([a-f0-9]{32})'/", $raw, $matches)) {
            return null;
        }
        return $raw === $this->content($settings, $matches[1]) ? $matches[1] : null;
    }

    private function content(Settings $settings, string $generation): string
    {
        // Never copy an unused Redis password into a Memcached installation.
        $configuration = $settings->enabled('memcached_cache') ? [
            'backend' => 'memcached',
            'memcached_host' => $settings->string('memcached_host'),
            'memcached_port' => max(1, min(65535, $settings->integer('memcached_port'))),
            'memcached_prefix' => $settings->string('memcached_prefix'),
            'memcached_persistent_id' => $settings->string('memcached_persistent_id'),
        ] : [
            'backend' => 'redis',
            'host' => $settings->string('redis_host'),
            'port' => max(1, min(65535, $settings->integer('redis_port'))),
            'database' => max(0, $settings->integer('redis_db')),
            'password' => $settings->string('redis_password'),
            'prefix' => $settings->string('redis_prefix'),
            'scheme' => $settings->enabled('redis_tls') ? 'tls' : 'tcp',
        ];
        $configuration = ['generation' => $generation] + $configuration;
        return "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($configuration, true) . ";\n";
    }

    public function remove(): void
    {
        if (is_file($this->file) && @unlink($this->file) && function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->file, true);
        }
    }
}
