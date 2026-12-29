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
                check(wp_cache_delete_multiple([3, 'absent'], 'numbers') === [3 => true, 'absent' => false]);
                check(!wp_cache_set(" \t", 'invalid') && !wp_cache_add('', 1));
                $GLOBALS['suspend'] = true;
                check(!wp_cache_add('single', 1));
                check(wp_cache_add_multiple([9 => 1]) === [9 => false]);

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

    public function testMalformedRuntimeConfigFallsBackToRequestLocalCache(): void
    {
        foreach (['object-cache.php', 'object-cache-memcached.php'] as $dropIn) {
            $this->exercise($dropIn, <<<'PHP'
                mkdir(WP_CONTENT_DIR . '/cache/wps-cache', 0755, true);
                file_put_contents(WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php', '<?php broken code');
                class Redis { public function __construct() { echo 'unexpected Redis connection'; } }
                class Memcached { public function __construct() { echo 'unexpected Memcached connection'; } }
                PHP, <<<'PHP'
                check(wp_cache_set(1, 'saved locally') && wp_cache_get(1) === 'saved locally');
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
            mkdir(WP_CONTENT_DIR . '/cache/wps-cache', 0755, true);
            file_put_contents(WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php',
                '<?php return ["host" => "saved", "password" => "test-only", "port" => 6380];');
            define('WP_REDIS_HOST', 'override');
            define('WP_REDIS_MAXTTL', 30);
            class Redis {
                public const OPT_READ_TIMEOUT = 1;
                public static array $values = [];
                public static array $requests = [];
                public static array $sizes = [];
                public function connect(...$args): bool { return $args[0] === 'override' && $args[1] === 6380; }
                public function auth($password): bool { return $password === 'test-only'; }
                public function setOption(...$args): bool { return true; }
                public function set($key, $value, $options = []): bool {
                    if (($options['EX'] ?? 0) !== 30) return false;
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
                    $count = count(self::$values);
                    foreach ($keys as $key) unset(self::$values[$key]);
                    return $count - count(self::$values);
                }
                public function pipeline(): object {
                    return new class($this) {
                        private array $results = [];
                        public function __construct(private Redis $store) {}
                        public function set(...$args): void { $this->results[] = $this->store->set(...$args); }
                        public function del($key): void { $this->results[] = $this->store->del($key); }
                        public function exec(): array {
                            Redis::$sizes[] = count($this->results);
                            return $this->results;
                        }
                    };
                }
            }
            PHP, <<<'PHP'
            check(!defined('WP_REDIS_PASSWORD') && !defined('WP_REDIS_PORT'));
            check(wp_cache_set('payload', ['ok' => true], 'posts'));
            check(wp_cache_set('flag', false, 'posts'));
            check(wp_cache_set('bad', 'value', 'posts'));
            check(wp_cache_flush_runtime());
            check(wp_cache_replace('bad', 'updated', 'posts'));
            check(wp_cache_flush_runtime());
            $prefix = substr(array_key_first(Redis::$values), 0, -strlen('payload'));
            check(str_starts_with($prefix, 'wpsc-v2:') && str_ends_with($prefix, ':global:5:posts:'));
            Redis::$values[$prefix . 'bad'] = 'S:invalid';
            Redis::$values['foreign:posts:123'] = 'other site';
            Redis::$values['wp_posts:legacy'] = 'not in this namespace';
            check(wp_cache_set('local', 'local value', 'posts'));
            $result = wp_cache_get_multiple(['payload', 'flag', 'bad', 'local'], 'posts');
            check($result === ['payload' => ['ok' => true], 'flag' => false, 'bad' => false, 'local' => 'local value']);
            check(Redis::$requests === [[$prefix . 'payload', $prefix . 'flag', $prefix . 'bad']]);
            check(wp_cache_get('flag', 'posts', false, $found) === false && $found);
            check(wp_cache_get('bad', 'posts', false, $found) === false && !$found);
            check(wp_cache_flush_group('posts'));
            $untouched = ['foreign:posts:123' => 'other site', 'wp_posts:legacy' => 'not in this namespace'];
            check(Redis::$values === $untouched);
            $runtime = new WPSCache\Cache\Object\RedisObjectCache([]);
            $runtime->set('sample', false);
            check($runtime->get('sample') === false);
            $runtime->delete('sample');
            check($runtime->get('sample') === null);
            $runtime->set('sample', 73);
            check($runtime->get('sample') === 73);
            $runtime->purge();
            check($runtime->get('sample') === null);
            check(Redis::$values === $untouched);
            $data = range(0, 1024);
            $ok = array_fill(0, count($data), true);
            check(wp_cache_set_multiple($data, 'posts', 300) === $ok);
            check(Redis::$sizes === [512, 512, 1]);
            check(wp_cache_add_multiple([1 => 99, 1025 => 'new'], 'posts') === [1 => false, 1025 => true]);
            Redis::$requests = [];
            check(wp_cache_get_multiple($data, 'posts', true) === $data);
            check(array_map('count', Redis::$requests) === [512, 512, 1]);
            Redis::$sizes = [];
            check(wp_cache_delete_multiple([...$data, 'missing'], 'posts') === $ok + ['missing' => false]);
            check(Redis::$sizes === [512, 512, 2]);
            check(wp_cache_set('a:b', 'first', 'g') && wp_cache_set('b', 'second', 'g:a'));
            check(wp_cache_flush_group('g') && wp_cache_get('b', 'g:a', true) === 'second');
            define('WP_REDIS_DISABLE_GROUP_FLUSH', true);
            check(!wp_cache_supports('flush_group') && !wp_cache_flush_group('g:a'));
            check(wp_cache_get('b', 'g:a') === 'second');
            check(wp_cache_flush() && Redis::$values === $untouched);
            PHP);
    }

    public function testMemcachedBatchesOnlyRemoteMisses(): void
    {
        $this->exercise('object-cache-memcached.php', <<<'PHP'
            class Memcached {
                public const OPT_BINARY_PROTOCOL = 1;
                public static array $values = [];
                public static array $reads = [];
                public static array $writes = [];
                public static array $deletes = [];
                public function setOption(...$args): bool { return true; }
                public function getServerList(): array { return ['fake']; }
                public function get($key): mixed { return self::$values[$key] ?? false; }
                public function add($key, $value, $ttl): bool { self::$values[$key] = $value; return true; }
                public function setMulti($values, $ttl): bool {
                    self::$writes[] = count($values);
                    self::$values = $values + self::$values;
                    return true;
                }
                public function deleteMulti($keys): array {
                    self::$deletes[] = count($keys);
                    $results = [];
                    foreach ($keys as $key) {
                        $results[$key] = isset(self::$values[$key]) ? true : 16;
                        unset(self::$values[$key]);
                    }
                    return $results;
                }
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
            $data = range(0, 1024);
            $ok = array_fill(0, count($data), true);
            check(wp_cache_set_multiple($data) === $ok && wp_cache_flush_runtime());
            check(wp_cache_get_multiple($data) === $data);
            check(wp_cache_delete_multiple([...$data, 'missing']) === $ok + ['missing' => false]);
            check(Memcached::$writes === [3, 512, 512, 1]);
            check(Memcached::$reads === [1, 2, 512, 512, 1]);
            check(Memcached::$deletes === [512, 512, 2]);
            PHP);
    }

    public function testMemcachedCounterRacesExpiryAndGenerationIsolation(): void
    {
        $this->exercise('object-cache-memcached.php', <<<'PHP'
            define('MULTISITE', true);
            class Memcached {
                public const GET_EXTENDED = 2, RES_DATA_EXISTS = 12;
                public static array $values = [], $casExpirations = [];
                public static int $conflicts = 1;
                public static string $pool, $competing;
                public function __construct($id) { self::$pool = $id; }
                public function getServerList(): array { return ['fake']; }
                public function get($key, $callback = null, $flags = 0): mixed {
                    if (!isset(self::$values[$key])) return false;
                    return $flags === self::GET_EXTENDED
                        ? ['value' => self::$values[$key], 'cas' => 123]
                        : self::$values[$key];
                }
                public function add($key, $value, $ttl): bool {
                    return !isset(self::$values[$key]) && $this->set($key, $value, $ttl);
                }
                public function set($key, $value, $ttl): bool { self::$values[$key] = $value; return true; }
                public function cas($token, $key, $value, $expires): bool {
                    self::$casExpirations[] = $expires;
                    if (self::$conflicts-- > 0) {
                        self::$values[$key] = self::$competing;
                        return false;
                    }
                    return $token === 123 && $this->set($key, $value, $expires);
                }
                public function getResultCode(): int { return self::RES_DATA_EXISTS; }
            }
            PHP, <<<'PHP'
            check(Memcached::$pool === 'wpsc:wps-cache:127.0.0.1:11211');
            $start = time();
            check(wp_cache_set('competing', 20, 'totals', 90));
            Memcached::$competing = end(Memcached::$values);
            check(wp_cache_set('n', 1, 'totals', 90));
            check(wp_cache_incr('n', 2, 'totals') === 22);
            check(count(Memcached::$casExpirations) === 2);
            check(Memcached::$casExpirations[1] >= $start + 90 && Memcached::$casExpirations[1] <= time() + 90);
            check(wp_cache_decr('n', 30, 'totals') === 0);
            check(!wp_cache_incr('missing', 2, 'totals'));
            Memcached::$conflicts = 99;
            check(wp_cache_incr('n', 1, 'totals') === false && Memcached::$conflicts === 94);
            check(wp_cache_get('n', 'totals') === 20);
            wp_cache_add_non_persistent_groups(['local']);
            $count = count(Memcached::$values);
            check(wp_cache_set('k', 4, 'local') && count(Memcached::$values) === $count);
            wp_cache_add_global_groups(['custom']);
            check(wp_cache_set('k', 5, 'custom'));
            check(wp_cache_set('k', 6, 'posts'));
            check(wp_cache_switch_to_blog(2) && wp_cache_get('k', 'posts') === false);
            check(wp_cache_set('k', 7, 'posts') && wp_cache_flush_group('posts'));
            check(wp_cache_get('k', 'posts') === false && wp_cache_get('k', 'custom') === 5);
            check(wp_cache_switch_to_blog(1) && wp_cache_get('k', 'posts') === 6);
            check(wp_cache_get('k', 'local') === false);
            check(wp_cache_flush() && wp_cache_get('k', 'custom') === false);
            check(wp_cache_set('k', 'after', 'posts'));
            unset(Memcached::$values[array_key_first(Memcached::$values)]);
            $GLOBALS['wp_object_cache'] = new WP_Object_Cache();
            check(wp_cache_get('k', 'posts') === false);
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
            function is_multisite(): bool { return defined('MULTISITE') && MULTISITE; }
            function wp_suspend_cache_addition(): bool { return $GLOBALS['suspend'] ?? false; }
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
