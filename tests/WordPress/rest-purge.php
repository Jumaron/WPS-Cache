<?php

/** Time one purge against an otherwise empty WPS-Cache REST cache on a disposable site. */
global $wpdb;
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    !defined('WPSC_VERSION') || wp_using_ext_object_cache() || get_option('wpsc_rest_cache_keys', []) ||
    $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 1",
        $wpdb->esc_like('_transient_wpsc_rest_') . '%',
        $wpdb->esc_like('_transient_timeout_wpsc_rest_') . '%',
    ))
) {
    throw new RuntimeException('Use WP-CLI on a local loopback site with an empty database-backed REST cache.');
}

$cache = new WPSCache\Cache\Rest\RestResponseCache(new WPSCache\Config\Settings(['rest_cache' => true]));
$prefix = 'wps-probe-' . bin2hex(random_bytes(6));
$keys = [];
$hook = version_compare($GLOBALS['wp_version'], '6.8', '>=') ? 'set_transient' : 'setted_transient';
add_action($hook, static function ($key) use (&$keys) {
    if (str_starts_with($key, 'wpsc_rest_v2_')) {
        $keys[$key] = true;
    }
});
// Count distinct slots, allowing for hash collisions.
for ($index = 0; count($keys) < 100 && $index < 200; ++$index) {
    $request = new WP_REST_Request('GET', '/wp/v2/posts');
    $request->set_query_params(['slug' => ["$prefix-$index"]]);
    $cache->read(null, $request);
    $response = $cache->capture(new WP_REST_Response(['id' => $index]), [], $request);
    $cache->write($response, null, $request);
}
if (count($keys) !== 100 || get_option('wpsc_rest_cache_keys')) {
    throw new RuntimeException('Expected 100 distinct entries with no shared key index.');
}

// wpdb looks up the table charset on its first update. With randomly
// distributed slots the setup can perform only inserts, leaving this cold.
$schemaQueries = 0;
$countSchema = static function (string $sql) use ($wpdb, &$schemaQueries): string {
    if ($sql === "SHOW FULL COLUMNS FROM `$wpdb->options`") {
        ++$schemaQueries;
    }
    return $sql;
};
add_filter('query', $countSchema);
try {
    $queries = get_num_queries();
    $start = hrtime(true);
    $cache->purge();
    $elapsed = (hrtime(true) - $start) / 1e6;
    $queries = get_num_queries() - $queries;
} finally {
    remove_filter('query', $countSchema);
}
foreach ($keys as $key => $_) {
    if (get_transient($key) !== false || get_option('_transient_timeout_' . $key) !== false) {
        throw new RuntimeException('A cached response or its timeout survived the purge.');
    }
}
if ($schemaQueries > 1 || $queries - $schemaQueries > 3) {
    throw new RuntimeException("Expected at most 3 purge queries and one optional wpdb schema lookup, saw $queries total ($schemaQueries schema).");
}
WP_CLI::success(sprintf('%s purged 100 entries in %.3f ms using %d queries (%d schema).', WPSC_VERSION, $elapsed, $queries, $schemaQueries));
