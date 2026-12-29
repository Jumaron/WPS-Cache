<?php

declare(strict_types=1);

/**
 * Measure one disposable loopback installation or compare a pair with ext-curl.
 * Use matching content, query variants and a working page cache.
 */
if (PHP_SAPI !== 'cli' || !extension_loaded('curl')) {
    exit(1);
}

[$script, $before, $after, $article, $iterations] = array_pad($argv, 5, null);
$single = $before === '--single';
$ports = $single ? [(int) $after] : [(int) $before, (int) $after];
$count = (int) ($iterations ?? 30);
if (
    min($ports) < 1 || max($ports) > 65535 || (!$single && $ports[0] === $ports[1]) ||
    !preg_match('~^/[\w./-]+$~D', (string) $article) || $count < 3 || $count > 500
) {
    fwrite(STDERR, "Usage: php $script BEFORE_PORT|--single AFTER_PORT /article/ [iterations, 3-500]\n");
    exit(1);
}

/** @return array{ms:float, cache:string, encoding:string, bytes:int} */
function sample(int $port, string $path, string $encoding = 'identity', bool $bypass = false, ?CurlHandle $client = null): array
{
    $client ??= curl_init();
    curl_reset($client);
    $headers = [];
    curl_setopt_array($client, [
        CURLOPT_URL => "http://127.0.0.1:$port$path",
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 20,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'WPS-Cache local benchmark',
        CURLOPT_HTTPHEADER => $bypass ? ['Cookie: wp-postpass_benchmark=1'] : [],
        CURLOPT_ENCODING => $encoding,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower($key)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($client);
    $info = curl_getinfo($client);
    if (!is_string($body) || $info['http_code'] !== 200 || !str_contains($body, '</html>')) {
        throw new RuntimeException("Unexpected response from $port$path (HTTP {$info['http_code']}) " . curl_error($client));
    }
    return [
        'ms' => $info['total_time'] * 1000,
        'cache' => $headers['x-wps-cache'] ?? 'BYPASS',
        'encoding' => $headers['content-encoding'] ?? 'identity',
        'bytes' => (int) $info['size_download'],
    ];
}

/** @param list<float> $times */
function percentile(array $times, float $fraction): float
{
    sort($times);
    return round($times[(int) ceil(count($times) * $fraction) - 1], 3);
}

$run = bin2hex(random_bytes(6));
// Reuse loopback connections for single-site runs. The historical paired
// comparison measures a fresh connection per request.
$connection = $single ? curl_init() : null;
foreach ($ports as $port) {
    sample($port, '/', client: $connection);
    sample($port, $article, client: $connection);
}

$report = [];
foreach ([
    'home' => ['/', 'HIT', 'identity'],
    'article' => [$article, 'HIT', 'identity'],
    'gzip' => [$article, 'HIT', 'gzip'],
    'miss' => [$article, 'MISS', 'identity'],
    'cookie' => [$article, 'BYPASS', 'identity'],
] as $case => [$path, $expected, $encoding]) {
    $samples = $expected === 'HIT' ? $count * 4 : $count;
    $times = [[], []];
    $bytes = [];
    for ($i = -4; $i < $samples; ++$i) {
        $url = $expected === 'MISS' ? "$path?wpsc_bench=$run-$i" : $path;
        // Alternate the order of each pair. The first four pairs warm up PHP and WordPress.
        $order = $single ? [0] : ($i % 2 === 0 ? [0, 1] : [1, 0]);
        foreach ($order as $side) {
            $result = sample($ports[$side], $url, $encoding, $expected === 'BYPASS', $connection);
            // 0.3.1 bypassed the early hit for a post cookie, then wrote a new MISS.
            $legacyMiss = !$single && $case === 'cookie' && $side === 0 && $result['cache'] === 'MISS';
            if ((!$legacyMiss && $result['cache'] !== $expected) || $result['encoding'] !== $encoding) {
                throw new RuntimeException("Unexpected $case response on port {$ports[$side]} " . json_encode($result));
            }
            if ($i >= 0) {
                $times[$side][] = $result['ms'];
                $bytes[$side] = $result['bytes'];
            }
        }
    }

    $report[$case]['requests_per_site'] = $samples;
    foreach ($single ? ['site'] : ['before', 'after'] as $side => $label) {
        $report[$case][$label] = [
            'median_ms' => percentile($times[$side], 0.50),
            'p95_ms' => percentile($times[$side], 0.95),
            'wire_body_bytes' => $bytes[$side],
        ];
    }
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
