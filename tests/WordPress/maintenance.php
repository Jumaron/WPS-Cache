<?php

/** Run via wp eval-file on a disposable site. No existing content is selected for cleanup. */
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    !defined('WPSC_VERSION') || is_multisite() || wp_using_ext_object_cache()
) {
    throw new RuntimeException('Use WP-CLI on a local single-site loopback installation with the built-in object cache.');
}

global $wpdb;
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$optimizer = new WPSCache\Maintenance\DatabaseOptimizer([]);
$prefix = 'wpsc_probe_' . bin2hex(random_bytes(6)) . '_';
$original = [];
$created = [];
$scratch = static function (string $key) use ($wpdb, $prefix, &$original, &$created): void {
    // MySQL cannot self-join a TEMPORARY table. Create isolated, randomly named
    // empty copies and point only this CLI request at them.
    $name = $prefix . $key;
    if ($wpdb->query($wpdb->prepare('CREATE TABLE %i LIKE %i', $name, $wpdb->$key)) === false) {
        throw new RuntimeException("Could not create fixture table $key.");
    }
    $original[$key] = $wpdb->$key;
    $created[] = $name;
    $wpdb->$key = $name;
};
$insert = static function (string $key, array $row) use ($wpdb, $prefix): void {
    if ($wpdb->$key !== $prefix . $key || !$wpdb->insert($wpdb->$key, $row)) {
        throw new RuntimeException("Could not create fixture row in $key.");
    }
};

$base = random_int(1000000000, 1900000000);
$trash = $base;
$restored = $base + 1;
$attachment = $base + 2;
$orphan = $base + 3;
$draft = $base + 4;
$oldDraft = $base + 5;
$child = $base + 6;
$restore = static function (int $id) use ($wpdb, $trash, $restored): void {
    if ($id === $trash) {
        $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $restored]);
    }
};
try {
    foreach (['posts', 'postmeta', 'comments', 'commentmeta', 'term_relationships', 'termmeta', 'usermeta'] as $key) {
        $scratch($key);
    }
    foreach ([
        [$trash, 'trash', 'post'], [$restored, 'trash', 'post'], [$attachment, 'trash', 'attachment'],
        [$draft, 'auto-draft', 'post'], [$oldDraft, 'auto-draft', 'post'], [$child, 'inherit', 'attachment'],
    ] as [$id, $status, $type]) {
        $insert('posts', [
            'ID' => $id, 'post_name' => "probe-$id", 'post_status' => $status, 'post_type' => $type,
            'post_parent' => $id === $child ? $trash : 0,
            'post_date' => $id === $oldDraft ? '2020-01-01 01:00:00' : current_time('mysql'),
            'post_content' => '', 'post_title' => 'Probe', 'post_excerpt' => '', 'to_ping' => '',
            'pinged' => '', 'post_content_filtered' => '',
        ]);
    }
    foreach ([[$trash, $trash, '1'], [$restored, $restored, 'spam']] as [$id, $post, $status]) {
        $insert('comments', ['comment_ID' => $id, 'comment_post_ID' => $post, 'comment_approved' => $status,
            'comment_author' => 'Probe', 'comment_content' => 'Probe']);
        $insert('commentmeta', ['comment_id' => $id, 'meta_key' => 'probe', 'meta_value' => 'yes']);
    }
    foreach ([$trash, $orphan, $restored] as $id) {
        $insert('postmeta', ['post_id' => $id, 'meta_key' => 'probe', 'meta_value' => 'yes']);
        $check(get_post_meta($id, 'probe', true) === 'yes', 'Could not prime post metadata.');
    }
    foreach (['user', 'term', 'comment'] as $type) {
        $insert($type . 'meta', [$type . '_id' => $orphan, 'meta_key' => 'probe', 'meta_value' => 'yes']);
    }
    add_action('before_delete_post', $restore);
    $optimizer->processCleanup(['trashed_posts', 'auto_drafts', 'spam_comments']);
    $check(get_post($trash) === null && get_post($oldDraft) === null, 'Selected content survived.');
    $check(get_post_status($restored) === 'draft', 'A restored post was deleted.');
    $check(get_post_status($draft) === 'auto-draft', 'An active auto-draft was deleted.');
    $check(get_post($attachment)?->post_type === 'attachment', 'Media was deleted.');
    $check((int) get_post($child)?->post_parent === 0, 'Child attachment was not reassigned.');
    $check((int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->comments") === 0, 'A child or spam comment survived.');
    $check(get_post_meta($trash, 'probe', true) === '', 'Deleted post metadata remained cached.');
    $optimizer->processCleanup(['orphan_postmeta', 'orphan_commentmeta', 'orphan_termmeta', 'orphan_usermeta']);
    $check(get_post_meta($orphan, 'probe', true) === '', 'Orphan post metadata remained cached.');
    $check(get_post_meta($restored, 'probe', true) === 'yes', 'A valid metadata row was deleted.');
    foreach (['commentmeta', 'termmeta', 'usermeta'] as $key) {
        $check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->$key}") === 0, "$key cleanup failed.");
    }

    $scratch('options');
    $now = time();
    for ($i = 1; $i <= 249; ++$i) {
        $insert('options', ['option_name' => "_transient_probe_$i", 'option_value' => 'kept']);
    }
    foreach ([
        '_transient_boundary' => 'live', '_transient_timeout_boundary' => $now + 3600,
        '_transient_expired' => 'old', '_transient_timeout_expired' => $now - 60,
        '_site_transient_expired' => 'old', '_site_transient_timeout_expired' => $now - 60,
        'not_a_transient' => 'preserve',
    ] as $name => $value) {
        $insert('options', ['option_name' => $name, 'option_value' => $value]);
    }
    $stats = $optimizer->getStats();
    $check($stats['all_transients'] === 252 && $stats['expired_transients'] === 2, 'Transient statistics are incorrect.');
    $optimizer->processCleanup(['expired_transients']);
    $check((int) $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->options") === 252, 'Expired value/timeout pairs were not removed.');
    $check(get_option('_transient_boundary') === 'live', 'A current transient was cleared.');
    $optimizer->processCleanup(['all_transients']);
    $check(get_option('_transient_boundary') === false, 'A transient survived in the runtime cache.');
    $check($wpdb->get_col("SELECT option_name FROM $wpdb->options") === ['not_a_transient'], 'Full cleanup crossed its scope or left a split pair.');
} finally {
    remove_action('before_delete_post', $restore);
    foreach ($original as $key => $table) {
        $wpdb->$key = $table;
    }
    wp_cache_flush_runtime();
    foreach ($created as $table) {
        $wpdb->query($wpdb->prepare('DROP TABLE %i', $table));
    }
}
WP_CLI::success("$checks isolated maintenance checks passed.");
