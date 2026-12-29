<?php

/** Time one purge against an otherwise empty WPS-Cache REST index on a disposable site. */
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    !defined('WPSC_VERSION') || wp_using_ext_object_cache() || get_option('wpsc_rest_cache_keys', [])
) {
    throw new RuntimeException('Use WP-CLI on a local loopback site with an empty database-backed REST cache.');
}

$cache = new WPSCache\Cache\Rest\RestResponseCache(new WPSCache\Config\Settings(['rest_cache' => true]));
$prefix = 'wps-probe-' . bin2hex(random_bytes(6));
for ($index = 0; $index < 100; ++$index) {
    $request = new WP_REST_Request('GET', '/wp/v2/posts');
    $request->set_query_params(['slug' => "$prefix-$index"]);
    $cache->write(new WP_REST_Response(['id' => $index]), null, $request);
}
$keys = get_option('wpsc_rest_cache_keys', []);
if (count($keys) !== 100) {
    throw new RuntimeException('The expected 100 entries were not created.');
}

$queries = get_num_queries();
$start = hrtime(true);
$cache->purge();
$elapsed = (hrtime(true) - $start) / 1e6;
$queries = get_num_queries() - $queries;
foreach ($keys as $key) {
    if (get_transient($key) !== false || get_option('_transient_timeout_' . $key) !== false) {
        throw new RuntimeException('A cached response or its timeout survived the purge.');
    }
}
WP_CLI::success(sprintf('%s purged 100 entries in %.3f ms using %d queries.', WPSC_VERSION, $elapsed, $queries));
