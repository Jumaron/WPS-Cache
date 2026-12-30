<?php
/** wp eval-file tests/WordPress/admin-lists.php --user=1 on a disposable site */
use WPSCache\Cache\Object\AdminListCache;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
    || !preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D', home_url())
    || !defined('WP_Object_Cache::WPSC_BACKEND') || !wp_using_ext_object_cache() || !get_current_user_id()) {
    throw new RuntimeException('Use a disposable local installation with a WPS object cache and an admin user.');
}
require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
$table = new class extends WP_List_Table {
    public function __construct() {}
    public function dates(string $type): string
    {
        ob_start();
        try {
            $this->months_dropdown($type);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
};
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
global $wpdb;
$media = static fn() => apply_filters('media_library_months_with_files', null);
$hasMonth = static fn(array $months, string $year): bool => in_array($year, array_map('strval', array_column($months, 'year')), true);
$mime = 'application/x-local-' . bin2hex(random_bytes(6));
$attachment = 0;
$post = 0;
$original = $_GET;
$admin = get_current_user_id();
try {
    unset($_GET['post_status']);
    $native = $table->dates('attachment');
    $types = get_available_post_mime_types();
    (new AdminListCache())->boot();
    $check($table->dates('attachment') === $native, 'Cold date filter changed.');
    $check(get_available_post_mime_types() === $types, 'Cold MIME filters changed.');
    $months = $media();
    $check(!$hasMonth($months, '1983'), 'Use fresh lab fixtures without media from 1983.');
    wp_cache_flush_runtime();
    $before = $wpdb->num_queries;
    $check($table->dates('attachment') === $native && get_available_post_mime_types() === $types && $media() == $months, 'Warm filters changed.');
    $check($wpdb->num_queries === $before, 'Warm filters queried the database.');
    if ($months) {
        $months[0]->text = 'changed by caller';
        $check(!isset($media()[0]->text), 'Localized label leaked into a later call.');
    }
    $attachment = wp_insert_attachment(['post_title' => 'Cache fixture', 'post_status' => 'inherit',
        'post_mime_type' => $mime, 'post_date' => '1983-05-01 10:00:00']);
    $check($attachment > 0 && in_array($mime, get_available_post_mime_types(), true), 'New file type missing.');
    $check($hasMonth($media(), '1983') && str_contains($table->dates('attachment'), '198305'), 'New month missing.');
    wp_update_post(['ID' => $attachment, 'post_date' => '1983-06-01 10:00:00']);
    $check(str_contains($table->dates('attachment'), '198306') && !str_contains($table->dates('attachment'), '198305'), 'Edit returned stale months.');
    wp_delete_attachment($attachment, true);
    $attachment = 0;
    $check(!in_array($mime, get_available_post_mime_types(), true) && !$hasMonth($media(), '1983'), 'Deleted attachment remained visible.');

    $post = wp_insert_post(['post_type' => 'post', 'post_title' => 'List cache fixture', 'post_status' => 'publish', 'post_date' => '1984-05-01 10:00:00']);
    $check($post > 0 && str_contains($table->dates('post'), '198405'), 'Post month missing.');
    wp_trash_post($post);
    $check(!str_contains($table->dates('post'), '198405'), 'Trashed post in normal list.');
    $_GET['post_status'] = 'trash';
    $check(str_contains($table->dates('post'), '198405'), 'Wrong trash months.');
    unset($_GET['post_status']);
    $check(!str_contains($table->dates('post'), '198405'), 'Trash filter polluted normal list.');
    get_available_post_mime_types();
    wp_set_current_user(0);
    $before = $wpdb->num_queries;
    get_available_post_mime_types();
    $check($wpdb->num_queries === $before + 1, 'Another user shared the same entry.');
    wp_set_current_user($admin);
    add_filter('pre_get_available_post_mime_types', static fn() => ['custom']);
    add_filter('pre_months_dropdown_query', static fn() => []);
    add_filter('media_library_months_with_files', static fn() => []);
    $check(get_available_post_mime_types() === ['custom'] && $media() === [] && $table->dates('post') === '', 'Overrode another provider.');
} finally {
    wp_set_current_user($admin);
    $_GET = $original;
    if ($attachment) {
        wp_delete_attachment($attachment, true);
    }
    if ($post) {
        wp_delete_post($post, true);
    }
}
WP_CLI::success(WP_Object_Cache::WPSC_BACKEND . " passed $checks admin filter checks.");
