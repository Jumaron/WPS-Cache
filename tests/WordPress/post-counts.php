<?php
/** wp eval-file tests/WordPress/post-counts.php --user=1 on disposable WordPress 7.2+. */
use WPSCache\Cache\Object\AdminListCache;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || !preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D', home_url())
    || !defined('WP_Object_Cache::WPSC_BACKEND') || !wp_using_ext_object_cache()
    || !current_user_can('read_private_posts') || version_compare(get_bloginfo('version'), '7.2', '<')) {
    throw new RuntimeException('Use disposable WordPress 7.2+ with a WPS object cache and an admin user.');
}

$admin = get_current_user_id();
$queries = $checks = 0;
$check = static function (bool $ok, string $reason) use (&$checks) {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
    ++$checks;
};
$trace = static function ($sql) use (&$queries) {
    if (str_contains($sql, 'COUNT(*) AS num_posts')) {
        ++$queries;
    }
    return $sql;
};
$load = static function (string $perm, int $expected) use (&$queries, $check) {
    wp_cache_flush_runtime();
    $before = $queries;
    $counts = wp_count_posts('post', $perm);
    $check($queries === $before + $expected, 'Wrong SQL count at check ' . $before . ' for ' . $perm);
    return $counts;
};
$user = wp_create_user('counts_' . bin2hex(random_bytes(6)), wp_generate_password());
$check(is_int($user), 'Could not create fixture user');
$post = 0;
try {
    $baseline = wp_count_posts();
    (new AdminListCache())->bootPostCounts();
    add_filter('query', $trace);
    $post = wp_insert_post(['post_title' => 'Private count fixture', 'post_status' => 'private', 'post_author' => $admin]);
    $check($post > 0, 'Fixture insert failed');
    $first = $load('', 1);
    $check((int) $first->private === (int) $baseline->private + 1, 'Missing private post');
    $first->private = -1;
    $check((int) $load('readable', 0)->private > 0, 'Returned a mutated reference');
    wp_set_current_user($user);
    $check((int) $load('readable', 1)->private === 0, 'Private count leaked');
    $check((int) $load('', 1)->private > 0, 'Unrestricted count changed');
    $check((int) $load('readable', 0)->private === 0, 'Permissions shared a cache key');
    wp_set_current_user($admin);
    wp_update_post(['ID' => $post, 'post_status' => 'publish']);
    $check((int) $load('', 1)->publish === (int) $baseline->publish + 1, 'Publish not reflected');
    $filter = static function ($counts) {
        $counts->publish = -1;
        return $counts;
    };
    add_filter('wp_count_posts', $filter);
    $check($load('', 0)->publish === -1, 'Display filter skipped');
    remove_filter('wp_count_posts', $filter);
    $check((int) $load('', 0)->publish > 0, 'Display filter cached');
    wp_trash_post($post);
    $check((int) $load('', 1)->trash === (int) $baseline->trash + 1, 'Trash not reflected');
    $override = static fn() => (object) ['publish' => 999];
    add_filter('pre_wp_count_posts', $override);
    $check($load('', 0)->publish === 999, 'Custom provider replaced');
    remove_filter('pre_wp_count_posts', $override);
    wp_delete_post($post, true);
    $post = 0;
    $check($load('', 1) == $baseline, 'Deletion not reflected');
} finally {
    remove_filter('query', $trace);
    wp_set_current_user($admin);
    if ($post) {
        wp_delete_post($post, true);
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($user);
}
WP_CLI::success(WP_Object_Cache::WPSC_BACKEND . " passed $checks post count checks.");
