<?php

/** Fixture generator for two disposable local WordPress benchmark installations. */
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    get_option('permalink_structure') !== '/%postname%/' || !defined('WPSC_VERSION')
) {
    throw new RuntimeException('Use WP-CLI on a disposable loopback site with WPS-Cache and post-name permalinks.');
}

flush_rewrite_rules(false);
$paragraph = 'WordPress performance test text with a <strong>small emphasis</strong> and a link to '
    . '<a href="/cache-article-01/">related content</a>. ';
for ($index = 1; $index <= 32; ++$index) {
    $slug = sprintf('cache-article-%02d', $index);
    if (get_page_by_path($slug, OBJECT, 'post')) {
        continue;
    }
    $body = '<!-- wp:heading --><h2 class="wp-block-heading">Local cache test ' . $index . '</h2><!-- /wp:heading -->';
    $body .= str_repeat('<!-- wp:paragraph --><p>' . str_repeat($paragraph, 4) . '</p><!-- /wp:paragraph -->', 12);
    $body .= '<!-- wp:html --><script>window.cacheLab = 1 + 2;</script><style>.cache-test { color: red; }</style><!-- /wp:html -->';
    $result = wp_insert_post([
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_name' => $slug,
        'post_date' => sprintf('2026-01-%02d 12:%02d:00', intdiv($index, 2) + 1, $index),
        'post_title' => sprintf('Article %02d', $index),
        'post_content' => $body,
    ], true);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
}

if (!get_page_by_path('protected-lab', OBJECT, 'post')) {
    $result = wp_insert_post([
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_name' => 'protected-lab',
        'post_password' => bin2hex(random_bytes(6)),
        'post_title' => 'Protected test',
        'post_content' => 'SENSITIVE TEST CONTENT',
    ], true);
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
}
WP_CLI::success(sprintf('Seeded %s with %d published posts.', home_url(), wp_count_posts()->publish));
