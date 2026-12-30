<?php
/**
 * php tests/WordPress/redis-request.php <loopback article URL> <expected body text>
 * Run after verifying the active object-cache provider through WP-CLI.
 */
declare(strict_types=1);

$url = $argv[1] ?? '';
$expected = $argv[2] ?? '';
if (PHP_SAPI !== 'cli' || !preg_match('~^http://127\.0\.0\.1(?::[0-9]+)?/[a-zA-Z0-9_/-]+$~D', $url) || $expected === '') {
    throw new RuntimeException('Supply a disposable loopback WordPress article URL and expected body text.');
}
$handle = curl_init($url);
curl_setopt_array($handle, [
    CURLOPT_PROXY => '',
    CURLOPT_TIMEOUT => 20,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_HTTPHEADER => ['Cookie: wp-postpass_redis_benchmark=1', 'Accept-Encoding: identity'],
    CURLOPT_USERAGENT => 'WPS Cache Redis test',
]);
$samples = [];
for ($i = -4; $i < 12; ++$i) {
    $reply = curl_exec($handle);
    $offset = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    if (!is_string($reply) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200
        || stripos(substr($reply, 0, $offset), 'X-WPS-Cache:') !== false
        || !str_contains(substr($reply, $offset), $expected)) {
        throw new RuntimeException('Expected an uncached render of the selected article.');
    }
    if ($i >= 0) {
        $samples[] = curl_getinfo($handle, CURLINFO_TOTAL_TIME_T);
    }
}
echo json_encode($samples, JSON_THROW_ON_ERROR) . PHP_EOL;
