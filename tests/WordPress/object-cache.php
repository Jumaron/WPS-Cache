<?php

/**
 * Use a disposable loopback installation with the chosen WPS-Cache drop-in enabled.
 * Run from the WordPress root, adjusting the path and backend as needed.
 *
 * run=$(php -r 'echo bin2hex(random_bytes(16));')
 * wp eval-file tests/WordPress/object-cache.php redis seed "$run"
 * sleep 3
 * wp eval-file tests/WordPress/object-cache.php redis verify "$run"
 *
 * Use cleanup with the same ID if interrupted. For the switch test, use a
 * fresh ID and repeat it after each backend change on a single site.
 */
[$backend, $phase, $run] = array_pad($args ?? [], 3, '');
if (!in_array($backend, ['redis', 'memcached'], true) || !in_array($phase, ['seed', 'verify', 'cleanup', 'switch'], true)
    || !preg_match('/^[a-f0-9]{24,32}$/D', $run)) {
    throw new RuntimeException('Expected redis|memcached, seed|verify|cleanup|switch and a random 24–32 character lowercase hex ID.');
}
if (!defined('WP_CLI') || !WP_CLI || !defined('WPSC_VERSION') || wp_get_environment_type() !== 'local'
    || !preg_match('~^https?://127\.0\.0\.1(?::\d+)?(?:/[^?#]*)?$~D', home_url())
    || !wp_using_ext_object_cache() || !defined('WP_Object_Cache::WPSC_BACKEND') || WP_Object_Cache::WPSC_BACKEND !== $backend) {
    throw new RuntimeException("Use WP-CLI on a local loopback site with the WPS-Cache $backend drop-in active.");
}
$dropIn = WP_CONTENT_DIR . '/object-cache.php';
$template = WPSC_PLUGIN_DIR . 'includes/' . ($backend === 'redis' ? 'object-cache.php' : 'object-cache-memcached.php');
$localBackend = static function (string $backend): bool {
    $file = WP_CONTENT_DIR . '/cache/wps-cache/object-runtime.php';
    $config = is_file($file) && !is_link($file) ? include $file : [];
    if (($config['backend'] ?? null) !== $backend) {
        return false;
    }
    $host = $config['memcached_host'] ?? '';
    if ($backend === 'redis') {
        $host = defined('WP_REDIS_HOST') ? WP_REDIS_HOST : ($config['host'] ?? '');
        $scheme = defined('WP_REDIS_SCHEME') ? WP_REDIS_SCHEME : ($config['scheme'] ?? 'tcp');
        if (!in_array($scheme, ['tcp', 'tls'], true) || (defined('WP_REDIS_DISABLED') && WP_REDIS_DISABLED)) {
            return false;
        }
    }
    return in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
};
if (is_link($dropIn) || !is_file($dropIn) || !is_file($template)
    || (new ReflectionObject($GLOBALS['wp_object_cache']))->getFileName() !== realpath($dropIn)
    || hash_file('sha256', $dropIn) !== hash_file('sha256', $template) || !$localBackend($backend)) {
    throw new RuntimeException('Expected the current bundled drop-in and a loopback backend in the generated configuration.');
}

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
foreach (['flush_group', 'flush_runtime', 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple'] as $feature) {
    $check(wp_cache_supports($feature), "Enable $feature for the object-cache fixture.");
}
$group = "wpsc-test-$run";
$sibling = "$group:sibling";
$local = "$group:runtime";
$key = "$run:marker";
$counter = "$run:counter";
$short = "$run:short";
$missing = "$run:missing";
$marker = ['backend' => $backend, 'id' => $run, 'nested' => [0, false, null]];
if ($phase === 'switch') {
    global $wpdb;
    $check(!is_multisite(), 'Use a single site to compare local settings with the active backend.');
    $stored = maybe_unserialize($wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM $wpdb->options WHERE option_name = %s",
        'wpsc_settings'
    )));
    $check(is_array($stored) && $stored === get_option('wpsc_settings'), 'Cached settings differ from the database.');
    $check(!empty($stored[$backend . '_cache']), 'Active backend differs from the stored selection.');
    $runtime = new WPSCache\Infrastructure\WordPress\ObjectCacheConfig(WPSC_CACHE_DIR . 'object-runtime.php');
    $check($runtime->matches(new WPSCache\Config\Settings($stored)), 'The runtime configuration differs from the database.');
    $check(wp_cache_get($key, $group, true, $found) === false && !$found, 'A previous connection returned stale data.');
    $check(wp_cache_set($key, $marker, $group, 300) && wp_cache_flush_runtime()
        && wp_cache_get($key, $group, true) === $marker, 'No persistent marker for the next switch.');
    WP_CLI::success("Selected backend, active drop-in, cache and database agree for $backend.");
    return;
}
$extra = ["$run:false" => false, "$run:null" => null, "$run:empty" => ''];
$bulk = [];
// Cross the drop-ins' 512-key batch boundary with distinct, ordered values.
for ($i = 0; $i < 513; ++$i) {
    $bulk["$run:row:$i"] = ['id' => $i, 'title' => "Post $i"];
}
$keys = array_keys($bulk);
$cleanup = static function () use ($group, $sibling, $local, $key, $counter, $short, $missing, $keys, $extra): void {
    wp_cache_delete_multiple([$key, $counter, $short, $missing, ...array_keys($extra), ...$keys], $group);
    wp_cache_delete($key, $sibling);
    wp_cache_delete($key, $local);
};
wp_cache_add_global_groups([$sibling]);
if ($phase === 'cleanup') {
    $cleanup();
    WP_CLI::success("Requested deletion of this run's $backend keys.");
    return;
}

if ($phase === 'seed') {
    $check(wp_cache_add($key, $marker, $group, 300), 'Could not reserve the marker. Use a fresh run ID.');
    try {
        $check(wp_cache_flush_runtime() && wp_cache_get($key, $group, true, $found) === $marker && $found,
            'The backend did not retain the marker across a runtime flush. Check the client and connection.');
        $check(!wp_cache_add($key, 'duplicate', $group, 300), 'Duplicate add succeeded.');
        $check(wp_cache_set($key, 'other', $sibling, 300), 'Failed to seed the sibling group.');
        $check(wp_cache_set_multiple($bulk, $group, 300) === array_fill_keys($keys, true), 'Bulk set failed.');
        $check(wp_cache_add_multiple([$key => 'duplicate'] + $extra, $group, 300)
            === [$key => false] + array_fill_keys(array_keys($extra), true), 'Bulk add returned incorrect key statuses.');
        $check(wp_cache_set($counter, 5, $group, 300) && wp_cache_incr($counter, 3, $group) === 8, 'Increment failed.');
        wp_cache_add_non_persistent_groups([$local]);
        $check(wp_cache_set($key, 'runtime', $local, 300) && wp_cache_get($key, $local) === 'runtime', 'Runtime group failed.');
        $check(wp_cache_set($short, 2, $group, 2) && wp_cache_decr($short, 3, $group) === 0, 'Expiring counter failed.');
        $check(wp_cache_flush_runtime() && wp_cache_get($key, $local, true, $found) === false && !$found, 'Runtime flush failed.');
        $check((string) wp_cache_get($short, $group, true, $found) === '0' && $found, 'Missing counter before expiry.');
    } catch (Throwable $error) {
        $cleanup();
        throw $error;
    }
    WP_CLI::success("$backend seed passed $checks checks. Wait 3 seconds, then run verify within 5 minutes.");
    return;
}

try {
    $check(wp_cache_get($key, $group, true, $found) === $marker && $found, 'No persisted marker. Seed in a separate process first.');
    // Deliberately leave this group persistent in the second process to detect leaks.
    $check(wp_cache_get($key, $local, true, $found) === false && !$found, 'Runtime-only value reached the backend.');
    $check(wp_cache_get($short, $group, true, $found) === false && !$found, 'Counter TTL lost, or verify started too early.');
    foreach ($extra as $name => $expected) {
        $check(wp_cache_get($name, $group, true, $found) === $expected && $found, 'A falsey value was confused with a miss.');
    }
    $check(wp_cache_decr($counter, 2, $group) === 6 && wp_cache_decr($counter, 7, $group) === 0, 'Counter persistence or clamp failed.');
    $check(wp_cache_incr($missing, 1, $group) === false && !wp_cache_replace($missing, 1, $group, 300), 'A missing key was created.');
    $check(wp_cache_replace($key, 'updated', $group, 300) && wp_cache_get($key, $group, true) === 'updated', 'Replace failed.');
    $check(wp_cache_get_multiple([...$keys, $missing], $group, true) === $bulk + [$missing => false], 'Bulk read mismatch.');

    // Alternate order and force backend reads. Timings are descriptive, never pass criteria.
    $sample = array_slice($bulk, 0, 64, true);
    $sampleKeys = array_keys($sample);
    $times = ['single' => [], 'bulk' => []];
    for ($i = 0; $i < 10; ++$i) {
        foreach ($i % 2 ? ['single', 'bulk'] : ['bulk', 'single'] as $mode) {
            $values = [];
            $start = hrtime(true);
            if ($mode === 'bulk') {
                $values = wp_cache_get_multiple($sampleKeys, $group, true);
            } else {
                foreach ($sampleKeys as $name) {
                    $values[$name] = wp_cache_get($name, $group, true);
                }
            }
            $elapsed = (hrtime(true) - $start) / 1e6;
            $check($values === $sample, "Forced $mode read mismatch.");
            if ($i > 0) {
                $times[$mode][] = $elapsed;
            }
        }
    }
    sort($times['single']);
    sort($times['bulk']);
    $check(wp_cache_delete_multiple([...$keys, $missing], $group) === array_fill_keys($keys, true) + [$missing => false],
        'Bulk delete returned incorrect key statuses.');
    $check(wp_cache_get_multiple($keys, $group, true) === array_fill_keys($keys, false), 'Deleted rows survived.');
    if (is_multisite()) {
        $blog = get_current_blog_id();
        try {
            wp_cache_switch_to_blog($blog + 1);
            $check(wp_cache_get($key, $group) === false && wp_cache_get($key, $sibling, true) === 'other', 'Blog scope mismatch.');
        } finally {
            wp_cache_switch_to_blog($blog);
        }
    }
    $check(wp_cache_get($key, $group) === 'updated' && wp_cache_flush_group($group), 'Isolated group flush failed.');
    $check(wp_cache_get($key, $group, false, $found) === false && !$found, 'Group flush left a runtime hit.');
    $check(wp_cache_flush_runtime() && wp_cache_get($key, $group, true, $found) === false && !$found, 'Group flush left a backend hit.');
    $check(wp_cache_get($key, $sibling, true) === 'other', 'Group flush invalidated a sibling group.');
    $check(wp_cache_delete($key, $sibling) && wp_cache_get($key, $sibling, true, $found) === false && !$found, 'Single delete failed.');
} finally {
    $cleanup();
}
WP_CLI::success(sprintf('%s verify passed %d checks. Median of 9 runs for 64 forced reads, %.3f ms single and %.3f ms bulk.',
    $backend, $checks, $times['single'][4], $times['bulk'][4]));
