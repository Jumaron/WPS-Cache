<?php

declare(strict_types=1);

use WPSCache\Bootstrap\Application;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\WordPress\EarlyCacheConfig;
use WPSCache\Config\Settings;

const SAMPLES = 15;
const PAGE = '<p>Cacheable WordPress content.</p>';

if (($argv[1] ?? '') === '--sample') {
    define('ABSPATH', $argv[3] . '/');
    if ($argv[4] === 'hit') {
        define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
        $_SERVER = [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/',
            'HTTP_HOST' => 'example.test', 'HTTPS' => 'on', 'HTTP_ACCEPT_ENCODING' => 'gzip',
        ];
        $reader = $argv[2] . '/WPS-Cache/includes/advanced-cache-template.php';
        // Hits exit from the drop-in. Capture elapsed time separately from the compressed body.
        register_shutdown_function(static function () use (&$start): void {
            fwrite(STDERR, (string) ((hrtime(true) - $start) / 1e6));
        });
        $start = hrtime(true);
        require $reader;
        throw new RuntimeException('Cache miss during benchmark.');
    }

    require $argv[2] . '/tests/bootstrap.php';
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'HTTPS' => 'on'];
    update_option('wpsc_version', WPSC_VERSION);
    $before = count(get_included_files());
    $initial = memory_get_usage();
    $start = hrtime(true);
    Application::boot();
    do_action('plugins_loaded');
    $elapsed = hrtime(true) - $start;
    echo json_encode([
        'ms' => $elapsed / 1e6,
        'files' => count(get_included_files()) - $before,
        'KiB' => (memory_get_usage() - $initial) / 1024,
    ], JSON_THROW_ON_ERROR);
    exit;
}

function sample(string $checkout, string $site, string $mode, string $expected): array
{
    $command = [PHP_BINARY, __FILE__, '--sample', $checkout, $site, $mode];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start benchmark process.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || !is_string($output)) {
        throw new RuntimeException("Benchmark failed in $checkout: $error");
    }
    if ($mode === 'hit') {
        if (!is_numeric($error) || $output !== $expected) {
            throw new RuntimeException("Unexpected hit output in $checkout: $error");
        }
        return ['hit' => (float) $error];
    }
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

$roots = ['current' => dirname(__DIR__)];
if (isset($argv[1])) {
    $roots['baseline'] = realpath($argv[1]) ?: throw new InvalidArgumentException('Cannot find checkout.');
}

$site = dirname(__DIR__) . '/tests/.tmp/benchmark-' . bin2hex(random_bytes(6));
define('ABSPATH', $site . '/');
require dirname(__DIR__) . '/tests/bootstrap.php';
register_shutdown_function(static fn() => CacheDirectory::removeTree($site));
$directory = WPSC_CACHE_DIR . 'html/example.test/';
mkdir($directory, 0755, true);
(new EarlyCacheConfig(WPSC_CACHE_DIR . 'runtime.php'))->write(new Settings());
$html = '<html>' . str_repeat(PAGE, 2000) . '</html>';
$compressed = gzencode($html, 6);
file_put_contents($directory . 'index.html', $html);
file_put_contents($directory . 'index.html.gz', $compressed);

$samples = [];
for ($i = 0; $i <= SAMPLES; ++$i) {
    foreach ($roots as $label => $root) {
        $boot = sample($root, $site, 'boot', '');
        $hit = sample($root, $site, 'hit', $compressed);
        if ($i > 0) {
            $samples[$label][] = $boot + $hit;
        }
    }
}

printf("PHP %s CLI, median of %d after warmup. Boot through plugins_loaded with WP stubs. Separate gzip hit with metrics.\n", PHP_VERSION, SAMPLES);
foreach ($samples as $label => $rows) {
    $median = static function (string $metric) use ($rows): float {
        $values = array_column($rows, $metric);
        sort($values, SORT_NUMERIC);
        return $values[intdiv(count($values), 2)];
    };
    printf("%-10s boot %7.3f ms   %3d files   %7.1f KiB retained   hit %7.3f ms\n",
        $label, $median('ms'), $median('files'), $median('KiB'), $median('hit'));
}
