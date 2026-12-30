<?php

/** Run on a disposable single site with local services and no object drop-in. */
use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Object\MemcachedObjectCache;
use WPSCache\Cache\Object\RedisObjectCache;
use WPSCache\Config\Settings;

if (!defined('WP_CLI') || !WP_CLI || !defined('WPSC_VERSION') || is_multisite()
    || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) || wp_get_environment_type() !== 'local'
    || wp_using_ext_object_cache() || defined('WP_REDIS_SCHEME') || !extension_loaded('redis') || !extension_loaded('memcached')) {
    throw new RuntimeException('Use a disposable local installation with built-in object caching and loopback Redis and Memcached.');
}

$checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$prefix = 'wpsc-test-' . bin2hex(random_bytes(10)) . ':';
$settings = new Settings(['memcached_prefix' => $prefix, 'memcached_persistent_id' => '']);
$redis = new RedisObjectCache($settings, prefix: $prefix);
$other = new RedisObjectCache($settings, prefix: $prefix . 'other:');
$mem = new MemcachedObjectCache($settings);
$manager = new CacheManager();
$manager->register($redis);
$manager->register($mem);
$manager->initializeCache();
$check(!$manager->errors() && !$manager->clearVarnishCache(), 'Unexpected module state.');
$client = $redis->getConnection();
$check($client instanceof Redis && $redis->getConnection() === $client && $redis->getConnectionError() === null, 'Redis connection failed.');
$check($mem->isConnected() && !empty($mem->stats()['version']), 'Memcached diagnostics failed.');
$raw = new Memcached();
$raw->addServer('127.0.0.1', 11211);
$marker = $prefix . 'other';
try {
    $payload = ['count' => 3, 'items' => [0, false, null, 'photo']];
    $redis->set('record', $payload, 60);
    $other->set('record', 'preserve', 60);
    $check($redis->get('record') === $payload && $other->get('record') === 'preserve', 'Redis namespace collision.');
    $redis->set('remove', false, 0);
    $check($redis->get('remove') === false, 'Stored false became a cache miss.');
    $redis->delete('remove');
    $check($redis->get('remove') === null, 'Delete failed.');
    $check($manager->clearRedisCache() && $redis->get('record') === null, 'Selective purge failed.');
    $check($other->get('record') === 'preserve', 'Another Redis prefix was purged.');
    $redis->set('record', 'again', 60);
    $check($redis->get('record') === 'again', 'Redis prefix lost after purge.');
    $check($raw->set($marker, 'preserve', 60), 'Memcached marker was not stored.');
    $mem->purge();
    $check($raw->get($marker) === 'preserve', 'Memcached cleared an unrelated key.');
} finally {
    $raw->delete($marker);
    $redis->delete('record');
    $redis->delete('remove');
    $other->delete('record');
}
WP_CLI::success("$checks runtime adapter checks passed.");
