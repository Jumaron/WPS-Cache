<?php
/**
 * wp eval-file tests/WordPress/redis-performance.php wps|roc [rounds]
 * Use the same disposable installation for both runs. Never flush the database.
 */
[$driver, $rounds] = array_pad($args ?? [], 2, 11);
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' || is_multisite()
    || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url())
    || !defined('WP_REDIS_HOST') || WP_REDIS_HOST !== '127.0.0.1' || !extension_loaded('redis')
    || !wp_using_ext_object_cache() || !in_array($driver, ['wps', 'roc'], true)
    || ($driver === 'wps' ? !defined('WP_Object_Cache::WPSC_BACKEND') || WP_Object_Cache::WPSC_BACKEND !== 'redis'
        : !defined('WP_REDIS_VERSION') || defined('WP_Object_Cache::WPSC_BACKEND'))
    || (int) $rounds < 3 || (int) $rounds > 100) {
    throw new RuntimeException('Use a disposable local site with a matching active Redis drop-in and loopback WP_REDIS_HOST.');
}
$group = 'wpsc-bench-' . bin2hex(random_bytes(8));
$data = [];
for ($i = 1; $i <= 64; ++$i) {
    $data['item'.$i] = ['id' => $i, 'title' => 'Article ' . $i, 'summary' => str_repeat('WordPress ', 16)];
}
$keys = array_keys($data);
$single = $keys[0];
$entry = $data[$single];
$strings = array_fill_keys($keys, str_repeat('Cache payload ', 12));
$all = [...$keys, 'number', 'plain', 'new', 'absent'];
$check = static function (bool $valid, string $test): void {
    if (!$valid) {
        throw new RuntimeException("Unexpected cache result for $test.");
    }
};
$reports = [];
$record = static function (string $metric, int $count, callable $call, mixed $expected) use (&$reports, &$round, $check): void {
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $value = $call();
    }
    $elapsed = (hrtime(true) - $start) / (1000 * $count);
    $check($value === $expected, $metric);
    if ($round >= 0) {
        $reports[$metric][] = round($elapsed, 3);
    }
};
try {
    $check(wp_cache_set_multiple($data, $group, 300) == array_fill_keys($keys, true), 'seed');
    $check(wp_cache_flush_runtime() && wp_cache_get_multiple($keys, $group, true) === $data, 'cross-runtime read');
    $check(wp_cache_set('plain', 'text', $group, 300), 'string seed');
    for ($round = -2; $round < (int) $rounds; ++$round) {
        $record('runtime_read', 3000, static fn() => wp_cache_get($single, $group), $entry);
        $record('runtime_64', 80, static fn() => wp_cache_get_multiple($keys, $group), $data);
        $record('get_string', 60, static fn() => wp_cache_get('plain', $group, true), 'text');
        $record('get_array', 60, static fn() => wp_cache_get($single, $group, true), $entry);
        $record('miss', 60, static fn() => wp_cache_get('absent', $group, true), false);
        $record('get_64_arrays', 12, static fn() => wp_cache_get_multiple($keys, $group, true), $data);
        $record('set_string', 60, static fn() => wp_cache_set('plain', 'text', $group, 300), true);
        $record('set_array', 60, static fn() => wp_cache_set($single, $entry, $group, 300), true);
        $record('replace', 40, static fn() => wp_cache_replace($single, $entry, $group, 300), true);
        $record('set_64_strings', 12, static fn() => wp_cache_set_multiple($strings, $group, 300), array_fill_keys($keys, true));
        $record('get_64_strings', 12, static fn() => wp_cache_get_multiple($keys, $group, true), $strings);
        $record('set_64_arrays', 12, static fn() => wp_cache_set_multiple($data, $group, 300), array_fill_keys($keys, true));
        $check(wp_cache_set('number', 100, $group, 300), 'counter seed');
        $record('increment', 40, static fn() => wp_cache_incr('number', 1, $group), 140);
        $record('decrement', 40, static fn() => wp_cache_decr('number', 1, $group), 100);
        $record('delete_64', 1, static fn() => wp_cache_delete_multiple($keys, $group), array_fill_keys($keys, true));
        $check(wp_cache_get_multiple($keys, $group, true) === array_fill_keys($keys, false), 'deleted rows');
        $record('add_64', 1, static fn() => wp_cache_add_multiple($data, $group, 300), array_fill_keys($keys, true));
        $record('add', 1, static fn() => wp_cache_add('new', $entry, $group, 300), true);
        $record('delete', 1, static fn() => wp_cache_delete('new', $group), true);
        $check(wp_cache_get_multiple($keys, $group, true) === $data, 'persisted rows');
    }
} finally {
    wp_cache_delete_multiple($all, $group);
}
echo json_encode(['driver' => $driver, 'microseconds' => $reports], JSON_THROW_ON_ERROR) . PHP_EOL;
