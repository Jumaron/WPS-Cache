<?php

declare(strict_types=1);

namespace WPSCache\Tests\Integration;

use WPSCache\Tests\Framework\TestCase;

final class ObjectCacheDropInSafetyTest extends TestCase
{
    public function testBothDropInsSupportLocalOperationsWithoutAnExtension(): void
    {
        foreach (['object-cache.php', 'object-cache-memcached.php'] as $dropIn) {
            $this->exercise($dropIn, '', <<<'PHP'
                check(wp_cache_set(7, 'value'));
                check(wp_cache_get(7, '', true, $found) === 'value' && $found);
                check(wp_cache_delete(7));
                check(wp_cache_get(7, 'default', false, $found) === false && !$found);

                foreach (['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_group', 'flush_runtime'] as $feature) {
                    check(wp_cache_supports($feature) && function_exists('wp_cache_' . $feature));
                }
                check(wp_cache_add_multiple([2 => null, 3 => false], 'numbers') === [2 => true, 3 => true]);
                check(wp_cache_get(2, 'numbers', false, $found) === null && $found);
                check(!wp_cache_add(2, 'ignored', 'numbers'));
                check(wp_cache_replace(2, 4, 'numbers'));
                check(wp_cache_incr(2, 2, 'numbers') === 6 && wp_cache_decr(2, 10, 'numbers') === 0);
                check(wp_cache_incr('absent', 2, 'numbers') === false);
                check(wp_cache_set('counter', 'n/a', 'numbers') && wp_cache_incr('counter', 2, 'numbers') === 2);
                check(wp_cache_get_multiple([2, 3, 4], 'numbers') === [2 => 0, 3 => false, 4 => false]);
                check(wp_cache_get(3, 'numbers', false, $found) === false && $found);

                $object = (object) ['n' => 1];
                check(wp_cache_set('copy', $object));
                $object->n = 2;
                $local = wp_cache_get('copy');
                $local->n = 3;
                check(wp_cache_get('copy')->n === 1);
                check(wp_cache_flush_group('numbers') && wp_cache_get(2, 'numbers') === false);
                check(wp_cache_get('copy')->n === 1);
                check(wp_cache_flush_runtime() && wp_cache_get('copy') === false);
                check(wp_cache_flush() && wp_cache_close());
                PHP);
        }
    }

    public function testDisabledRedisNeverAttemptsAConnection(): void
    {
        $this->exercise('object-cache.php', <<<'PHP'
            define('WP_REDIS_DISABLED', true);
            class Redis {
                public function __construct() { echo 'unexpected connection'; }
            }
            PHP, <<<'PHP'
            check(wp_cache_set('probe', 'value') && wp_cache_get('probe') === 'value');
            PHP);
    }

    public function testRedisBulkReadsVerifySignaturesAndPreserveLocalHits(): void
    {
        $this->exercise('object-cache.php', <<<'PHP'
            class Redis {
                public const OPT_READ_TIMEOUT = 1;
                public static array $values = [];
                public static array $requests = [];
                public function connect(...$args): bool { return true; }
                public function setOption(...$args): bool { return true; }
                public function set($key, $value, $options = []): bool {
                    if (in_array('NX', $options, true) && isset(self::$values[$key])) return false;
                    if (in_array('XX', $options, true) && !isset(self::$values[$key])) return false;
                    self::$values[$key] = $value;
                    return true;
                }
                public function mget(array $keys): array {
                    self::$requests[] = $keys;
                    return array_map(fn($key) => self::$values[$key] ?? false, $keys);
                }
                public function get($key): mixed { return self::$values[$key] ?? false; }
                public function scan(&$cursor, $pattern, $count): array {
                    $cursor = 0;
                    return array_filter(array_keys(self::$values), fn($key) => fnmatch($pattern, $key));
                }
                public function del(...$keys): int {
                    foreach ($keys as $key) unset(self::$values[$key]);
                    return count($keys);
                }
            }
            PHP, <<<'PHP'
            check(wp_cache_set('payload', ['ok' => true], 'posts'));
            check(wp_cache_set('flag', false, 'posts'));
            check(wp_cache_set('bad', 'value', 'posts'));
            check(wp_cache_flush_runtime());
            check(wp_cache_replace('bad', 'updated', 'posts'));
            check(wp_cache_flush_runtime());
            Redis::$values['wp_posts:bad'] = 'S:invalid';
            Redis::$values['foreign:posts:123'] = 'other site';
            check(wp_cache_set('local', 'local value', 'posts'));
            $result = wp_cache_get_multiple(['payload', 'flag', 'bad', 'local'], 'posts');
            check($result === ['payload' => ['ok' => true], 'flag' => false, 'bad' => false, 'local' => 'local value']);
            check(Redis::$requests === [['wp_posts:payload', 'wp_posts:flag', 'wp_posts:bad']]);
            check(wp_cache_get('flag', 'posts', false, $found) === false && $found);
            check(wp_cache_get('bad', 'posts', false, $found) === false && !$found);
            check(wp_cache_flush_group('posts'));
            check(Redis::$values === ['foreign:posts:123' => 'other site']);
            $runtime = new WPSCache\Cache\Object\RedisObjectCache([]);
            $runtime->set('sample', false);
            check($runtime->get('sample') === false);
            $runtime->delete('sample');
            check($runtime->get('sample') === null);
            $runtime->set('sample', 73);
            check($runtime->get('sample') === 73);
            $runtime->purge();
            check($runtime->get('sample') === null);
            check(Redis::$values === ['foreign:posts:123' => 'other site']);
            PHP);
    }

    public function testMemcachedBatchesOnlyRemoteMisses(): void
    {
        $this->exercise('object-cache-memcached.php', <<<'PHP'
            class Memcached {
                public const OPT_BINARY_PROTOCOL = 1;
                public static array $values = [];
                public static array $reads = [];
                public function setOption(...$args): bool { return true; }
                public function getServerList(): array { return ['fake']; }
                public function get($key): mixed { return self::$values[$key] ?? false; }
                public function add($key, $value, $ttl): bool { self::$values[$key] = $value; return true; }
                public function setMulti($values, $ttl): bool { self::$values = $values + self::$values; return true; }
                public function getMulti($keys): array {
                    self::$reads[] = count($keys);
                    return array_intersect_key(self::$values, array_flip($keys));
                }
            }
            PHP, <<<'PHP'
            $data = ['a' => [1], 'b' => false, 'c' => null];
            check(wp_cache_set_multiple($data) === ['a' => true, 'b' => true, 'c' => true]);
            check(wp_cache_flush_runtime());
            check(wp_cache_get_multiple(['a']) === ['a' => [1]]);
            check(wp_cache_get_multiple(['a', 'b', 'c']) === $data);
            check(wp_cache_get_multiple(['a', 'b', 'c']) === $data);
            check(Memcached::$reads === [1, 2]);
            PHP);
    }

    private function exercise(string $dropIn, string $setup, string $assertions): void
    {
        $directory = $this->temporaryDirectory('object-cache');
        $script = <<<'PHP'
            <?php
            declare(strict_types=1);
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__);
            define('WP_CACHE_KEY_SALT', 'test');
            define('WP_REDIS_PREFIX', '');
            $table_prefix = 'wp_';
            $blog_id = 1;
            function is_multisite(): bool { return false; }
            function wp_suspend_cache_addition(): bool { return false; }
            function do_action(string $hook, mixed ...$args): void {}
            function check(bool $ok): void {
                if (!$ok) throw new RuntimeException('Cache assertion failed.');
            }
            PHP;
        $path = var_export(WPSC_PLUGIN_DIR . 'includes/' . $dropIn, true);
        $autoload = var_export(WPSC_PLUGIN_DIR . 'autoload.php', true);
        $script .= "\nrequire {$autoload};\n{$setup}\nrequire {$path};\nwp_cache_init();\n{$assertions}\necho 'safe';\n";

        $file = $directory . '/boot.php';
        file_put_contents($file, $script);
        // Disable optional ini modules. Never connect to a developer's real datastore.
        $output = $this->runPhp([PHP_BINARY, '-n', $file]);
        $this->assertSame('safe', $output, $dropIn . ': ' . $output);
    }
}
