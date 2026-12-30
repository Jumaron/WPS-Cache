<?php
/** Run on disposable loopback WordPress with WPS page caching, after wp wps-cache purge. */
use WPSCache\Config\Settings;
use WPSCache\Monitoring\PerformanceMonitor;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || !preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D', home_url()) || !defined('WPSC_VERSION')) {
    throw new RuntimeException('Run on disposable loopback WordPress.');
}
$monitor = new PerformanceMonitor(new Settings(['pagespeed_api_key' => '']));
$run = static function () use ($monitor) {
    $result = $monitor->runLabTest();
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
    return $result->get_data();
};
$cold = $run();
$warm = $run();
if (($cold['initial']['cache_status'] ?? null) !== 'MISS' || $cold['cache_status'] !== 'HIT'
    || $warm['cache_status'] !== 'HIT' || isset($warm['initial']) || $warm['bytes'] < 1) {
    throw new RuntimeException('Expected an initial MISS then HIT and a single warm HIT.');
}
$attempts = 0;
$failRepeat = static function ($response, $args, $url) use (&$attempts) {
    if ($url !== home_url('/')) {
        return $response;
    }
    ++$attempts;
    return match ($attempts) {
        1, 3 => ['headers' => ['x-wps-cache' => 'MISS'], 'response' => ['code' => 200], 'body' => 'test'],
        2 => new WP_Error('timeout', 'Test timeout'),
        default => ['headers' => ['x-wps-cache' => 'HIT'], 'response' => ['code' => 503], 'body' => 'error'],
    };
};
add_filter('pre_http_request', $failRepeat, 10, 3);
try {
    $failure = $run();
    if ($attempts !== 2 || $failure['cache_status'] !== 'MISS' || $failure['bytes'] !== 4
        || ($failure['repeat_error'] ?? null) !== 'Test timeout') {
        throw new RuntimeException('Failed verification must retain the first measurement.');
    }
    $failure = $run();
    if ($attempts !== 4 || $failure['cache_status'] !== 'MISS' || $failure['status'] !== 200
        || ($failure['failed_repeat']['status'] ?? null) !== 503 || empty($failure['repeat_error'])) {
        throw new RuntimeException('An HTTP error with a HIT header must not replace the first measurement.');
    }
} finally {
    remove_filter('pre_http_request', $failRepeat);
}
WP_CLI::success('Lab check verified cold, warm and failed repeat results.');
