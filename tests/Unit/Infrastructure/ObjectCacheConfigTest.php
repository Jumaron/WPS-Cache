<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\ObjectCacheConfig;
use WPSCache\Tests\Framework\TestCase;

final class ObjectCacheConfigTest extends TestCase
{
    public function testWritesTlsAndCredentialsForTheEarlyDropIn(): void
    {
        $directory = $this->temporaryDirectory('object-config');
        $file = $directory . '/object-runtime.php';
        $writer = new ObjectCacheConfig($file);
        $this->assertTrue($writer->write(new Settings([
            'redis_host' => 'redis.internal',
            'redis_port' => 6380,
            'redis_password' => 'a-special<>password',
            'redis_tls' => true,
        ])));
        $configuration = require $file;
        $this->assertSame('redis.internal', $configuration['host']);
        $this->assertSame('tls', $configuration['scheme']);
        $this->assertSame('a-special<>password', $configuration['password']);
        $writer->remove();
        $this->assertFalse(is_file($file));
    }

    public function testWritesSelectableMemcachedBackend(): void
    {
        $directory = $this->temporaryDirectory('memcached-config');
        $file = $directory . '/object-runtime.php';
        $writer = new ObjectCacheConfig($file);
        $this->assertTrue($writer->write(new Settings([
            'memcached_cache' => true,
            'memcached_host' => 'cache.internal',
            'memcached_port' => 11212,
            'memcached_prefix' => 'site:',
            'memcached_persistent_id' => 'site-cache',
            'redis_password' => 'unused-credential',
        ])));
        $configuration = require $file;
        $this->assertSame('memcached', $configuration['backend']);
        $this->assertSame('cache.internal', $configuration['memcached_host']);
        $this->assertSame(11212, $configuration['memcached_port']);
        $this->assertSame('site:', $configuration['memcached_prefix']);
        $this->assertFalse(array_key_exists('password', $configuration));
        $this->assertFalse(str_contains((string) file_get_contents($file), 'unused-credential'));
    }

    public function testOnlyConnectionChangesInvalidateMatchingRuntime(): void
    {
        $writer = new ObjectCacheConfig($this->temporaryDirectory('object-changes') . '/runtime.php');
        $this->assertTrue($writer->write(new Settings()));
        $this->assertTrue($writer->matches(new Settings(['html_minify' => true])));
        $this->assertFalse($writer->matches(new Settings(['redis_db' => 2])));
    }

    public function testReturningToABackendDoesNotReviveOldWordPressKeys(): void
    {
        $file = $this->temporaryDirectory('object-return') . '/runtime.php';
        $writer = new ObjectCacheConfig($file);
        $redis = new Settings(['redis_cache' => true]);
        $memcached = new Settings(['memcached_cache' => true]);
        $this->assertTrue($writer->write($redis));
        $first = $writer->generation($redis);
        $this->assertTrue(is_string($first) && strlen($first) === 32);
        $this->assertTrue($writer->write(new Settings(['redis_cache' => true, 'html_minify' => true])));
        $this->assertSame($first, $writer->generation($redis));
        $this->assertTrue($writer->write($memcached));
        $second = $writer->generation($memcached);
        $this->assertSame(null, $writer->generation($redis));
        $this->assertTrue($writer->write($redis));
        $this->assertTrue($writer->generation($redis) !== $first);
        $this->assertTrue($writer->write($memcached));
        $this->assertTrue($writer->generation($memcached) !== $second);
        file_put_contents($file, 'invalid', FILE_APPEND);
        $this->assertFalse($writer->matches($memcached));
    }
}
