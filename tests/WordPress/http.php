<?php

/**
 * Run with wp eval-file on a disposable, loopback-only site. Creates one
 * published post and removes it in finally. See docs/WORDPRESS_TESTS.md.
 */
if (
    !defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    !preg_match('~^http://127\.0\.0\.1(?::\d+)?$~D', home_url()) ||
    get_option('permalink_structure') !== '/%postname%/' || !defined('WPSC_VERSION') || !extension_loaded('curl')
) {
    throw new RuntimeException('Use WP-CLI with a disposable local site, post-name permalinks, WPS-Cache and cURL.');
}

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$request = static function (string $path, array $fields = [], string $method = 'GET'): array {
    $headers = [];
    $curl = curl_init(home_url('/') . ltrim($path, '/'));
    curl_setopt_array($curl, [
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_NOBODY => $method === 'HEAD',
        CURLOPT_USERAGENT => 'WPS-Cache local test',
        CURLOPT_HTTPHEADER => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($curl);
    if (!is_string($body)) {
        throw new RuntimeException(curl_error($curl));
    }
    return [
        'code' => curl_getinfo($curl, CURLINFO_HTTP_CODE),
        'body' => $body,
        'cache' => $headers['x-wps-cache'] ?? '',
        'rest' => $headers['x-wps-rest-cache'] ?? '',
        'headers' => $headers,
    ];
};

$slug = 'wps-probe-' . bin2hex(random_bytes(6));
$path = "/$slug/";
$id = wp_insert_post([
    'post_type' => 'post',
    'post_name' => $slug,
    'post_title' => $slug,
    'post_content' => 'First cache probe',
    'post_status' => 'publish',
], true);
if (is_wp_error($id)) {
    throw new RuntimeException($id->get_error_message());
}

try {
    $miss = $request($path);
    $hit = $request($path);
    $check($miss['code'] === 200 && $miss['cache'] === 'MISS', 'The fixture did not populate page cache.');
    $check($hit['code'] === 200 && $hit['cache'] === 'HIT', 'Page cache did not serve a hit.');
    $check(str_contains($hit['body'], 'First cache probe') && $miss['body'] === $hit['body'], 'Page body changed.');
    $plain = $request($path, ['Accept-Encoding: identity']);
    $check($plain['code'] === 200 && $plain['cache'] === 'HIT' && !isset($plain['headers']['content-encoding']), 'Identity delivery failed.');
    $check($plain['body'] === $hit['body'] && (int) ($plain['headers']['content-length'] ?? 0) === strlen($plain['body']), 'Incorrect identity bytes.');
    $check($plain['headers']['etag'] === $hit['headers']['etag'] && $plain['headers']['etag'] === '"' . hash('xxh128', $plain['body']) . '"', 'Identity validator changed.');
    $conditional = $request($path, ['Accept-Encoding: identity', 'If-None-Match: ' . $plain['headers']['etag']]);
    $check($conditional['code'] === 304 && $conditional['body'] === '' && ($conditional['headers']['etag'] ?? '') === $plain['headers']['etag'], 'Conditional identity response failed.');
    foreach ([$miss, $hit] as $response) {
        $check(str_contains($response['headers']['vary'] ?? '', 'User-Agent'), 'Missing device variation.');
    }
    $gzip = $request($path, ['Accept-Encoding: gzip']);
    $check(($gzip['headers']['content-encoding'] ?? '') === 'gzip', 'Expected gzip delivery.');
    $check(gzdecode($gzip['body']) === $hit['body'], 'Invalid compressed response.');
    $check($gzip['headers']['etag'] !== $hit['headers']['etag'], 'ETag reused across encodings.');
    $identity = $request($path, ['Accept-Encoding: gzip;q=0, br;q=0']);
    $check($identity['body'] === $hit['body'], 'Disabled encodings were served.');
    $preferred = $request($path, ['Accept-Encoding: identity;q=1, gzip;q=0.4']);
    if (($args[0] ?? '') === 'lsapi-gzip') {
        // Stock OpenLiteSpeed dynamic gzip may transform the identity bytes after PHP.
        $check(($preferred['headers']['content-encoding'] ?? '') === 'gzip'
            && gzdecode($preferred['body']) === $hit['body'], 'Unexpected LSAPI transformation.');
        $weakTag = 'W/' . $plain['headers']['etag'];
        $check(($preferred['headers']['etag'] ?? '') === $weakTag, 'LSAPI reused a strong identity validator.');
        $repeat = $request($path, ['Accept-Encoding: identity;q=1, gzip;q=0.4', 'If-None-Match: ' . $weakTag]);
        $check($repeat['code'] === 304 && $repeat['body'] === '' && ($repeat['headers']['etag'] ?? '') === $weakTag,
            'LSAPI conditional request failed.');
    } else {
        $check($preferred['body'] === $hit['body'], 'Explicit identity preference was ignored.');
    }
    $wildcard = $request($path, ['Accept-Encoding: br;q=0, *;q=1']);
    $check(($wildcard['headers']['content-encoding'] ?? '') === 'gzip', 'Wildcard negotiation failed.');
    $unchanged = $request($path, ['If-None-Match: ' . $hit['headers']['etag']]);
    $check($unchanged['code'] === 304 && $unchanged['body'] === '', 'Invalid conditional GET.');
    $weak = $request($path, ['If-None-Match: "older", W/' . $hit['headers']['etag']]);
    $check($weak['code'] === 304 && $weak['body'] === '', 'Weak validator list was ignored.');
    $redirect = $request(rtrim($path, '/'));
    $check($redirect['code'] === 301 && $redirect['cache'] === '', 'Warm cache suppressed a canonical redirect.');
    $check($request($path . '?utm_source=test')['cache'] === 'HIT', 'Tracking parameter fragmented the cache.');
    $check($request($path . '?b=2&a=1')['cache'] === 'MISS', 'Distinct query shared the base page.');
    $check($request($path . '?a=1&b=2')['cache'] === 'HIT', 'Query ordering fragmented the cache.');
    $mobile = ['User-Agent: iPhone Mobile'];
    $check($request($path, $mobile)['cache'] === 'MISS', 'Mobile reused desktop.');
    $check($request($path, $mobile)['cache'] === 'HIT', 'Mobile cache did not warm.');

    foreach ([
        'Cookie: wordpress_logged_in_test=1', 'Cookie: wp-postpass_test=1', 'Cookie: comment_author_test=1',
        'Cookie: woocommerce_items_in_cart=1', 'Cookie: wp_woocommerce_session_test=1', 'Authorization: Bearer probe',
        'X-WP-Nonce: probe', 'Cache-Control: no-store', 'Range: bytes=0-15',
    ] as $field) {
        $check($request($path, [$field])['cache'] === '', "Failed bypass for $field");
    }
    foreach (['POST', 'HEAD'] as $method) {
        $check($request($path, [], $method)['cache'] === '', "Failed $method bypass.");
    }
    foreach (['?_wpnonce=probe', '?preview=1', '?add-to-cart=1', '?unapproved=1&moderation-hash=probe', '?wc-ajax=test'] as $query) {
        $check($request($path . $query)['cache'] === '', "Failed query bypass for $query");
    }
    $missing = $request("/missing-$slug/");
    $check($missing['code'] === 404 && $missing['cache'] === '', 'Cached error page.');
    $comment = wp_insert_comment(['comment_post_ID' => $id, 'comment_content' => 'Awaiting approval', 'comment_approved' => 0]);
    $check($comment && $request($path)['cache'] === 'HIT', 'Unpublished comment evicted a public page.');
    wp_set_comment_status($comment, 'approve');
    $check($request($path)['cache'] === 'MISS', 'Approving a comment left a stale page.');
    wp_update_comment(['comment_ID' => $comment, 'comment_content' => 'Edited after approval']);
    $check($request($path)['cache'] === 'MISS', 'Editing an approved comment left a stale page.');
    wp_delete_comment($comment, true);
    $check($request($path)['cache'] === 'MISS', 'Deleting an approved comment left a stale page.');
    $settings = (new WPSCache\Config\SettingsRepository())->load();
    if ($settings->enabled('rest_cache')) {
        $api = "/wp-json/wp/v2/posts/$id";
        foreach ([$api, $api . '?_embed=1', "/wp-json/wp/v2/posts?slug=$slug&per_page=1"] as $route) {
            $first = $request($route);
            $second = $request($route);
            $check($first['rest'] === 'MISS' && $second['rest'] === 'HIT', "REST cache failed for $route");
            $check($first['code'] === 200 && $first['body'] === $second['body'], "Changed REST data for $route");
            foreach (['link', 'x-wp-total', 'x-wp-totalpages'] as $key) {
                $check(($first['headers'][$key] ?? null) === ($second['headers'][$key] ?? null), "Lost REST header $key");
            }
        }
        $check($request($api, ['Cookie: wp-postpass_test=1'])['rest'] === '', 'Private REST request was cached.');
    }
    // HTTP warmed the option index in another process since this CLI process read it.
    wp_cache_flush_runtime();
    wp_update_post(['ID' => $id, 'post_content' => 'Updated cache probe']);
    $updated = $request($path);
    $check($updated['cache'] === 'MISS' && str_contains($updated['body'], 'Updated cache probe'), 'Stale content after edit.');
    if ($settings->enabled('rest_cache')) {
        $check($request($api)['rest'] === 'MISS', 'Stale REST entry after edit.');
    }
    $previous = $request($path);
    wp_update_post(['ID' => $id, 'post_content' => 'Changed cache probe']);
    $request($path);
    $changed = $request($path, ['If-None-Match: ' . $previous['headers']['etag']]);
    $check($changed['code'] === 200 && str_contains($changed['body'], 'Changed cache probe'), 'Stale validator after same-size edit.');
    wp_update_post(['ID' => $id, 'post_name' => "$slug-renamed"]);
    $old = $request($path);
    $check($old['cache'] === '' && $old['code'] === 301, 'Old slug still cached.');
    $new = "/$slug-renamed/";
    $check($request($new)['cache'] === 'MISS', 'New slug unavailable.');
    wp_update_post(['ID' => $id, 'post_password' => bin2hex(random_bytes(8))]);
    $private = $request($new);
    $check($private['cache'] === '' && !str_contains($private['body'], 'Changed cache probe'), 'Protected page exposed.');
    $check(str_contains($private['headers']['cache-control'] ?? '', 'private'), 'Missing private cache control.');
} finally {
    wp_delete_post($id, true);
}
WP_CLI::success("$checks local WordPress HTTP checks passed.");
