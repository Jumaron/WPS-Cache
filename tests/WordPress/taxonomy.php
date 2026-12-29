<?php

/** Run via wp eval-file on a disposable local site. All cache fixtures use randomly named URLs. */
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    !defined('WPSC_VERSION') || !defined('WPSC_CACHE_DIR') || is_multisite() ||
    !get_option('permalink_structure')
) {
    throw new RuntimeException('Use WP-CLI with a disposable local WordPress site and pretty permalinks.');
}
if (wp_using_ext_object_cache()) {
    $runtimeFile = WPSC_CACHE_DIR . 'object-runtime.php';
    $runtime = is_file($runtimeFile) && !is_link($runtimeFile) ? require $runtimeFile : [];
    if (!defined('WP_Object_Cache::WPSC_BACKEND') || WP_Object_Cache::WPSC_BACKEND !== ($runtime['backend'] ?? null)) {
        throw new RuntimeException('Use the built-in cache or a local WPS-Cache backend.');
    }
    $host = WP_Object_Cache::WPSC_BACKEND === 'redis'
        ? (defined('WP_REDIS_HOST') ? WP_REDIS_HOST : ($runtime['host'] ?? ''))
        : ($runtime['memcached_host'] ?? '');
    if ($host !== '127.0.0.1') {
        throw new RuntimeException('Use a disposable loopback object cache for this fixture.');
    }
}
$settings = (new WPSCache\Config\SettingsRepository())->load();
if (!$settings->enabled('html_cache') || $settings->enabled('cf_enable') ||
    $settings->enabled('nginx_cache') || $settings->enabled('varnish_cache')) {
    throw new RuntimeException('Enable page caching and disable remote purge integrations for this fixture.');
}

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$prefix = 'wpsc-term-' . bin2hex(random_bytes(6));
$categories = [];
$files = [];
$directories = [];
$postId = 0;
$structure = static function ($format, $post) use (&$postId) {
    return $postId && (int) $post->ID === $postId ? '/%category%/%postname%/' : $format;
};
$warm = static function (string $url) use ($prefix, &$files, &$directories): string {
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!str_contains($path, $prefix) || str_contains($path, '..') || !str_starts_with($url, home_url('/'))) {
        throw new RuntimeException('Refusing to seed a non-fixture URL.');
    }
    $directory = WPSC_CACHE_DIR . 'html/127.0.0.1' . rtrim($path, '/');
    for ($dir = $directory; !is_dir($dir) && str_contains($dir, $prefix); $dir = dirname($dir)) {
        $directories[$dir] = true;
    }
    if (!wp_mkdir_p($directory)) {
        throw new RuntimeException('Could not create fixture directory.');
    }
    $file = $directory . '/index.html';
    $handle = fopen($file, 'xb');
    if (!$handle) {
        throw new RuntimeException('Could not seed fixture cache.');
    }
    $files[$file] = true;
    fwrite($handle, '<html>WPS Cache taxonomy probe</html>');
    fclose($handle);
    return $file;
};

try {
    foreach (['a', 'b', 'unrelated'] as $name) {
        $inserted = wp_insert_term("$prefix-$name", 'category');
        if (is_wp_error($inserted)) {
            throw new RuntimeException($inserted->get_error_message());
        }
        $categories[$name] = (int) $inserted['term_id'];
    }
    $id = wp_insert_post([
        'post_type' => 'post', 'post_status' => 'publish', 'post_title' => $prefix,
        'post_name' => "$prefix-post", 'post_category' => [$categories['a']],
    ], true);
    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }
    $postId = (int) $id;
    // Exercise the real core %category% token logic only on this post.
    add_filter('pre_post_link', $structure, 10, 2);
    $archives = array_map('get_category_link', $categories);
    $unrelated = $warm($archives['unrelated']);
    $page = $GLOBALS['wp_rewrite']->pagination_base;
    foreach ([['a', 'b'], ['b', 'a']] as $step => [$from, $to]) {
        $old = get_permalink($postId);
        $new = str_replace("/$prefix-$from/", "/$prefix-$to/", $old);
        $check($old !== $new, 'Expected a category-based permalink.');
        $pending = [
            $warm($old), $warm($new), $warm($archives[$from]), $warm($archives[$to]),
            $warm(trailingslashit($archives[$from]) . "$page/2/"),
            $warm(trailingslashit($archives[$to]) . "$page/2/"),
        ];
        $result = $step === 0
            ? wp_update_post(['ID' => $postId, 'post_category' => [$categories[$to]]], true)
            : wp_set_object_terms($postId, [$categories[$to]], 'category');
        $check(!is_wp_error($result) && get_permalink($postId) === $new, 'Unexpected updated permalink.');
        foreach ($pending as $file) {
            $check(!is_file($file), "Cache entry survived category change $step at $file");
        }
        $check(is_file($unrelated), 'Unrelated archive was purged.');
    }
    $added = $warm($archives['b']);
    wp_add_object_terms($postId, [$categories['b']], 'category');
    $check(!is_file($added), 'Appending a category left its archive warm.');
    $removed = $warm($archives['a']);
    $old = $warm(get_permalink($postId));
    wp_remove_object_terms($postId, [$categories['a']], 'category');
    $check(!is_file($old) && !is_file($removed), 'Direct removal left stale cache entries.');
    $check(is_file($unrelated), 'Direct edits purged an unrelated archive.');
} finally {
    remove_filter('pre_post_link', $structure, 10);
    if ($postId) {
        wp_delete_post($postId, true);
    }
    foreach ($categories as $termId) {
        wp_delete_term($termId, 'category');
    }
    foreach (array_keys($files) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    krsort($directories);
    foreach (array_keys($directories) as $directory) {
        @rmdir($directory);
    }
}
WP_CLI::success("$checks local taxonomy cache checks passed.");
