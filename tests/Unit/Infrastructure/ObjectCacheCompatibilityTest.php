<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Infrastructure;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\DropInManager;
use WPSCache\Infrastructure\WordPress\ObjectCacheCheck;
use WPSCache\Infrastructure\WordPress\ObjectCacheCompatibility;
use WPSCache\Infrastructure\WordPress\ObjectCacheConflict;
use WPSCache\Tests\Framework\TestCase;

final class ObjectCacheCompatibilityTest extends TestCase
{
    public function testRequiresAConfiguredBackendAndAcceptsAHealthyVerifiedBackend(): void
    {
        [$directory, $manager, $runtime] = $this->environment();
        $compatibility = new ObjectCacheCompatibility($manager, $runtime, static fn(string $backend, Settings $settings): ?string => null);

        $unconfigured = $compatibility->inspect(new Settings(), true);
        $this->assertFalse($unconfigured->compatible());
        $this->assertContains('Enable and save', $unconfigured->message());
        $this->assertContains('No object cache', (new ObjectCacheCheck(null))->message());
        $conflict = $compatibility->inspect(new Settings(['redis_cache' => true, 'memcached_cache' => true]));
        $this->assertFalse($conflict->compatible());
        $this->assertContains('cannot both', $conflict->message());

        $healthy = $compatibility->inspect(new Settings(['redis_cache' => true]), true);
        $this->assertTrue($healthy->compatible());
        $this->assertSame('redis', $healthy->backend);
    }

    public function testRejectsFailedHealthChecksAndForeignDropIns(): void
    {
        [$directory, $manager, $runtime] = $this->environment();
        $failed = new ObjectCacheCompatibility($manager, $runtime, static fn(string $backend, Settings $settings): ?string => 'Service health check failed.');
        $result = $failed->inspect(new Settings(['memcached_cache' => true]), true);
        $this->assertFalse($result->compatible());
        $this->assertContains('health check failed', $result->message());

        file_put_contents($directory . '/content/object-cache.php', '<?php // foreign object cache');
        $foreign = new ObjectCacheCompatibility($manager, $runtime, static fn(string $backend, Settings $settings): ?string => null);
        $result = $foreign->inspect(new Settings(['redis_cache' => true]), true);
        $this->assertFalse($result->compatible());
        $this->assertContains('Another plugin owns', $result->message());
    }

    /** @return array{string, DropInManager, string} */
    private function environment(): array
    {
        \WPTestState::$externalObjectCache = false;
        $directory = $this->temporaryDirectory('object-compatibility');
        mkdir($directory . '/templates');
        mkdir($directory . '/content');
        mkdir($directory . '/cache');
        file_put_contents($directory . '/templates/object-cache.php', '<?php // WPS Cache Redis object template');
        file_put_contents($directory . '/templates/object-cache-memcached.php', '<?php // WPS-Cache Memcached Object Cache Backend');
        return [
            $directory,
            new DropInManager($directory . '/templates', $directory . '/content'),
            $directory . '/cache/object-runtime.php',
        ];
    }

    public function testActiveRedisPluginBlocksBothBackendsBeforeProbingAndAfterAnEarlierSuccess(): void
    {
        [$directory, $manager, $runtime] = $this->environment();
        $calls = 0;
        $compatibility = new ObjectCacheCompatibility($manager, $runtime, static function () use (&$calls): ?string {
            ++$calls;
            return null;
        });
        $this->assertTrue($compatibility->inspect(new Settings(['redis_cache' => true]))->compatible());
        update_option('active_plugins', ['redis-cache/redis-cache.php']);
        add_filter('wpsc_object_cache_preflight', static fn(): array => []);
        $this->assertSame(ObjectCacheConflict::RedisPlugin, $manager->objectCacheConflict());
        foreach (['redis', 'memcached'] as $backend) {
            $result = $compatibility->inspect(new Settings([$backend . '_cache' => true]));
            $this->assertFalse($result->compatible());
            $this->assertContains('Redis Object Cache', $result->message());
            $this->assertFalse($manager->installObjectCache($backend));
        }
        $this->assertSame(1, $calls);
        $this->assertFalse(is_file($directory . '/content/object-cache.php'));
        update_option('active_plugins', []);
        $this->assertTrue($manager->installObjectCache('memcached'));
    }

    public function testForeignRuntimeOrLeftoverDropInLocksInstallationWithoutExecutingTheFile(): void
    {
        [$directory, $manager, $runtime] = $this->environment();
        \WPTestState::$externalObjectCache = true;
        $this->assertSame(ObjectCacheConflict::ExternalRuntime, $manager->objectCacheConflict());
        $this->assertFalse($manager->installObjectCache());
        \WPTestState::$externalObjectCache = false;
        $file = $directory . '/content/object-cache.php';
        $source = "<?php\n/** Plugin Name: Redis Object Cache Drop-In */\nthrow new RuntimeException();";
        file_put_contents($file, $source);
        $this->assertSame(ObjectCacheConflict::RedisDropIn, $manager->objectCacheConflict());
        $this->assertFalse($manager->installObjectCache('memcached'));
        $this->assertFalse($manager->removeObjectCache());
        $this->assertSame($source, file_get_contents($file));
    }

    public function testMemoizesSuccessfulChecksButSeparatesTheConnectionProbe(): void
    {
        [, $manager, $runtime] = $this->environment();
        $calls = 0;
        $compatibility = new ObjectCacheCompatibility($manager, $runtime, static function () use (&$calls): ?string {
            ++$calls;
            return null;
        });
        $settings = new Settings(['redis_cache' => true]);
        $this->assertTrue($compatibility->inspect($settings, false)->compatible());
        $this->assertSame(0, $calls);
        $this->assertTrue($compatibility->inspect($settings)->compatible());
        $this->assertTrue($compatibility->inspect($settings)->compatible());
        $this->assertSame(1, $calls);
    }
}
