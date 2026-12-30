<?php

/** Run in the main site of a disposable, loopback-only multisite. */
if (!defined('WP_CLI') || !WP_CLI || !defined('WPSC_VERSION') || !is_multisite() || !is_main_site()
    || wp_get_environment_type() !== 'local' || !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url())
    || get_site_option('wpsc_network_settings_enabled', false)) {
    throw new RuntimeException('Use a disposable local network in per-site mode.');
}
$sites = get_sites(['domain' => get_site()->domain, 'number' => 3]);
if (count($sites) !== 2) {
    throw new RuntimeException('Create a single test subsite with the same host.');
}
$child = (int) $sites[0]->blog_id === get_current_blog_id() ? $sites[1] : $sites[0];
$probe = 'audit-' . bin2hex(random_bytes(6));
$root = WPSC_CACHE_DIR . 'html/127.0.0.1';
$parentDir = $root . '/' . $probe;
$childDir = $root . $child->path . $probe;
$checks = 0;
$check = static function (bool $valid, string $message) use (&$checks): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$dropIn = WP_CONTENT_DIR . '/advanced-cache.php';
$original = hash_file('sha256', $dropIn);
$cache = new WPSCache\Cache\Page\PageCache([]);
try {
    if (defined('WP_Object_Cache::WPSC_BACKEND') && wp_using_ext_object_cache()) {
        $check(wp_cache_set('marker', 'main site', $probe, 60), 'Failed to seed a local cache group.');
        wp_cache_add_global_groups([$probe]);
        switch_to_blog((int) $child->blog_id);
        try {
            $check(wp_cache_get('marker', $probe) === false, 'A site-local entry became visible on another site.');
            $check(wp_cache_set('marker', 'shared', $probe, 60), 'Failed to seed the global cache group.');
        } finally {
            restore_current_blog();
        }
        wp_cache_add_global_groups([$probe]);
        $check(wp_cache_get('marker', $probe) === 'shared', 'A shared entry was lost after switching back.');
        $check(wp_cache_get('marker', $probe, true) === 'shared', 'Global entry was stored under a site prefix.');
        wp_cache_delete('marker', $probe);
    }
    foreach ([$parentDir, $childDir] as $dir) {
        wp_mkdir_p($dir);
        file_put_contents($dir . '/index.html', 'local probe');
    }
    $cache->purge();
    $check(!is_file($parentDir . '/index.html'), 'Main site page survived purge.');
    $check(is_file($childDir . '/index.html'), 'Subsite was cleared by main site.');
    file_put_contents($parentDir . '/index.html', 'local probe');
    switch_to_blog((int) $child->blog_id);
    try {
        $check(!WPSCache\Config\SettingsRepository::ownsSharedFiles(), 'A subsite owns network drop-ins.');
        $check(!WPSCache\Config\SettingsRepository::canManageSharedFiles(), 'A subsite can install shared files.');
        $cache->purge();
        $check(is_file($parentDir . '/index.html'), 'Subsite cleared the main site.');
        $check(!is_file($childDir . '/index.html'), 'Subsite page survived its own purge.');
    } finally {
        restore_current_blog();
    }
    $check($original === hash_file('sha256', $dropIn), 'Network drop-in was changed.');
} finally {
    foreach ([$parentDir, $childDir] as $dir) {
        @unlink($dir . '/index.html');
        @rmdir($dir);
    }
}
WP_CLI::success("$checks multisite checks passed.");
