<?php
/** Query Monitor 4 on a disposable, English-language loopback site only. */
declare(strict_types=1);

$site = getenv('WPSC_TEST_URL');
$user = getenv('WPSC_TEST_USER');
$password = getenv('WPSC_TEST_PASSWORD');
if (PHP_SAPI !== 'cli' || !$site || !preg_match('~^http://127\.0\.0\.1(:[0-9]+)?$~D', $site) || !$user || !$password) {
    throw new RuntimeException('Use loopback WordPress with WPSC_TEST_URL, WPSC_TEST_USER and WPSC_TEST_PASSWORD.');
}
$count = (int) ($argv[1] ?? 15);
if ($count < 1 || $count > 100) {
    throw new RuntimeException('Supply 1 to 100 samples per page.');
}
$pages = [
    'media' => '/wp-admin/upload.php?mode=list',
    'grid' => '/wp-admin/upload.php?mode=grid',
    'posts' => '/wp-admin/edit.php',
    'products' => '/wp-admin/edit.php?post_type=product',
    'article' => '/cache-article-01/',
];
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
    CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15, CURLOPT_ENCODING => 'identity',
]);
curl_setopt($ch, CURLOPT_URL, $site . '/wp-login.php');
curl_exec($ch);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['log' => $user, 'pwd' => $password, 'testcookie' => 1]));
curl_exec($ch);
if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 302) {
    throw new RuntimeException('Login failed.');
}
curl_setopt($ch, CURLOPT_HTTPGET, true);
foreach ($pages as $label => $path) {
    for ($i = -3; $i < $count; ++$i) {
        curl_setopt($ch, CURLOPT_URL, $site . $path);
        $reply = curl_exec($ch);
        $ms = curl_getinfo($ch, CURLINFO_TOTAL_TIME_T) / 1000;
        $offset = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        if (!is_string($reply) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200
            || preg_match('/^X-(?:WPS|LiteSpeed)-Cache:/mi', substr($reply, 0, $offset))
            || !str_contains($reply, '</html>') || !preg_match('/var QueryMonitorData = (.+);/', $reply, $match)) {
            throw new RuntimeException('Missing complete uncached response with Query Monitor on ' . $path . ' ' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
        }
        $data = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)['data'];
        $db = $data['db_queries']['data'];
        $overview = $data['overview']['data'];
        $cache = $data['cache']['data'];
        if (!isset($db['total_qs'], $overview['time_taken']) || empty($cache['has_object_cache']) || !empty($db['errors'])) {
            throw new RuntimeException('Missing query, timing or persistent cache data on ' . $path);
        }
        if ($i < 0) {
            continue;
        }
        $row = [
            'page' => $label, 'queries' => $db['total_qs'], 'http_ms' => $ms,
            'php_ms' => round(1000 * $overview['time_taken'], 3), 'bytes' => strlen($reply) - $offset,
        ];
        echo json_encode($row, JSON_THROW_ON_ERROR) . "\n";
    }
}
