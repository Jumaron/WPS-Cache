<?php
/**
 * wp eval-file tests/WordPress/redis-bulk.php wps|roc
 * Extra checks for cold decoding, unchanged revalidation and partial add collisions.
 * Times are individual 64-row calls. Run only on a disposable loopback installation.
 */

$driver = $args[0] ?? '';
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' || is_multisite()
    || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url())
    || !defined('WP_REDIS_HOST') || WP_REDIS_HOST !== '127.0.0.1' || !extension_loaded('redis')
    || !wp_using_ext_object_cache() || !in_array($driver, ['wps', 'roc'], true)
    || ($driver === 'wps' ? !defined('WP_Object_Cache::WPSC_BACKEND') || WP_Object_Cache::WPSC_BACKEND !== 'redis'
        : !defined('WP_REDIS_VERSION') || defined('WP_Object_Cache::WPSC_BACKEND'))) {
    throw new RuntimeException('Use a disposable local site with a matching active Redis drop-in and loopback WP_REDIS_HOST.');
}
$group = 'wpsc-bulk-' . bin2hex(random_bytes(8));
$data = [];
for ($i = 1; $i <= 64; ++$i) {
    $data['item' . $i] = ['id' => $i, 'title' => 'Article ' . $i, 'summary' => str_repeat('WordPress ', 16)];
}
$keys = array_keys($data);
$all = array_fill_keys($keys, true);
$half = array_slice($keys, 0, 32);
$added = array_fill_keys($half, true) + array_fill_keys(array_slice($keys, 32), false);
$reports = [];
$record = static function (string $metric, callable $call, array $expected) use (&$reports, &$round): void {
    $start = hrtime(true);
    $actual = $call();
    $elapsed = hrtime(true) - $start;
    if ($actual !== $expected) {
        throw new RuntimeException("Unexpected result for $metric.");
    }
    if ($round >= 0) {
        $reports[$metric][] = round($elapsed / 1000, 3);
    }
};
try {
    for ($round = -10; $round < 100; ++$round) {
        wp_cache_delete_multiple($keys, $group);
        wp_cache_flush_runtime();
        $record('add', static fn() => wp_cache_add_multiple($data, $group, 300), $all);
        wp_cache_flush_runtime();
        $record('first_read', static fn() => wp_cache_get_multiple($keys, $group, true), $data);
        $record('revalidate', static fn() => wp_cache_get_multiple($keys, $group, true), $data);
        wp_cache_delete_multiple($half, $group);
        wp_cache_flush_runtime();
        $record('mixed_add', static fn() => wp_cache_add_multiple($data, $group, 300), $added);
    }
} finally {
    wp_cache_delete_multiple($keys, $group);
}
echo json_encode(['driver' => $driver, 'microseconds' => $reports], JSON_THROW_ON_ERROR) . PHP_EOL;
