<?php

declare(strict_types=1);

namespace WPSCache\Admin\Analytics;

use Throwable;
use WPSCache\Cache\CacheManager;
use WPSCache\Cache\Object\MemcachedObjectCache;
use WPSCache\Cache\Object\RedisObjectCache;
use WPSCache\Config\Settings;

final readonly class MetricsCollector
{
    public const string CACHE_KEY = 'wpsc_stats_cache';

    public function __construct(private CacheManager $cacheManager, private Settings $settings)
    {
    }

    /** The dashboard has no percentile charts. Avoid loading and sorting up to 10,000 samples there. */
    public function getStats(bool $includeMonitoring = true): array
    {
        if (!$this->settings->enabled('enable_metrics')) {
            return [
                'timestamp' => current_time('mysql'),
                'html' => ['enabled' => false, 'files' => 0, 'size' => '0 B'],
                'redis' => ['enabled' => false, 'backend' => 'Object'],
                'system' => $this->getSystemStats(),
            ];
        }

        $stats = get_transient(self::CACHE_KEY);
        $refresh = !is_array($stats) || !isset($stats['html'], $stats['redis'], $stats['system']);
        if ($refresh) {
            $stats = [
                'timestamp' => current_time('mysql'),
                'html' => $this->getHtmlStats(),
                'redis' => $this->objectStats(),
                'system' => $this->getSystemStats(),
            ];
        }
        if ($includeMonitoring && !isset($stats['rum'], $stats['uptime'])) {
            $stats['rum'] = $this->getRumStats();
            $stats['uptime'] = $this->getUptimeStats();
            $refresh = true;
        }
        if ($refresh) {
            set_transient(self::CACHE_KEY, $stats, 5 * MINUTE_IN_SECONDS);
        }
        return $stats;
    }

    private function getHtmlStats(): array
    {
        if (!$this->settings->enabled('html_cache')) {
            return ['enabled' => false, 'files' => 0, 'size' => '0 B'];
        }
        $dir = WPSC_CACHE_DIR . 'html/';
        $count = 0;
        $size = 0;
        if (is_dir($dir)) {
            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                );
                foreach ($iterator as $file) {
                    if ($file->getExtension() === 'html' && !$file->isLink() && $file->isFile()) {
                        $size += $file->getSize();
                        $count++;
                    }
                }
            } catch (\RuntimeException) {
                // A concurrent purge may remove the directory during traversal.
                $count = -1;
            }
        }

        return [
            'enabled' => true,
            'files' => $count,
            'size' => size_format($size),
            'traffic' => $this->pageTraffic(),
        ];
    }

    /** @return array{hits: int, misses: int, hit_ratio: float} */
    private function hitStats(int $hits, int $misses): array
    {
        $total = $hits + $misses;
        return [
            'hits' => $hits,
            'misses' => $misses,
            'hit_ratio' => $total > 0 ? round($hits / $total * 100, 2) : 0.0,
        ];
    }

    /** @return array<string, int|float> */
    private function pageTraffic(): array
    {
        $file = WPSC_CACHE_DIR . 'page-metrics.json';
        $metrics = is_file($file) ? json_decode((string) @file_get_contents($file), true) : [];
        return $this->hitStats((int) ($metrics['hits'] ?? 0), (int) ($metrics['misses'] ?? 0)) + [
            'stale_hits' => (int) ($metrics['stale_hits'] ?? 0),
            'bytes_served' => (int) ($metrics['bytes_served'] ?? 0),
        ];
    }

    private function objectStats(): array
    {
        $driver = $this->cacheManager->getDriver('memcached') ?? $this->cacheManager->getDriver('redis');
        try {
            if ($driver instanceof MemcachedObjectCache) {
                if (!$driver->isConnected()) {
                    return $this->disconnected('Memcached');
                }
                $info = $driver->stats();
                return $this->hitStats((int) ($info['get_hits'] ?? 0), (int) ($info['get_misses'] ?? 0)) + [
                    'enabled' => true,
                    'connected' => true,
                    'backend' => 'Memcached',
                    'memory_used' => size_format((int) ($info['bytes'] ?? 0)),
                    'uptime' => round((int) ($info['uptime'] ?? 0) / DAY_IN_SECONDS, 1),
                ];
            }
            if (!$driver instanceof RedisObjectCache) {
                return ['enabled' => false, 'backend' => 'Object'];
            }
            $redis = $driver->getConnection();
            if ($redis === null) {
                return $this->disconnected('Redis', $driver->getConnectionError());
            }
            try {
                $info = $redis->info();
            } catch (Throwable) {
                // Some managed Redis services allow normal commands but restrict INFO.
                if ($driver->getConnection() === null) {
                    return $this->disconnected('Redis');
                }
                $info = [];
            }
            return $this->hitStats((int) ($info['keyspace_hits'] ?? 0), (int) ($info['keyspace_misses'] ?? 0)) + [
                'enabled' => true,
                'connected' => true,
                'backend' => 'Redis',
                'memory_used' => $info['used_memory_human'] ?? 'Unknown',
                'uptime' => $info['uptime_in_days'] ?? 0,
            ];
        } catch (Throwable) {
            // Do not store transport exceptions or credentials in the dashboard transient.
            return $this->disconnected($driver instanceof MemcachedObjectCache ? 'Memcached' : 'Redis');
        }
    }

    private function disconnected(string $backend, ?string $message = null): array
    {
        return [
            'enabled' => true,
            'connected' => false,
            'backend' => $backend,
            'error' => $message ?: 'Connection could not be established.',
        ];
    }

    private function getSystemStats(): array
    {
        return [
            "php_version" => PHP_VERSION,
            "server" => $_SERVER["SERVER_SOFTWARE"] ?? "Unknown",
            "memory_limit" => ini_get("memory_limit"),
            "max_exec" => ini_get("max_execution_time"),
        ];
    }

    /** @return array<string, int|float> */
    private function getRumStats(): array
    {
        $entries = get_option('wpsc_rum_metrics', []);
        $entries = is_array($entries) ? $entries : [];
        $result = ['samples' => count($entries)];
        foreach (['lcp', 'cls', 'inp', 'ttfb'] as $metric) {
            $values = [];
            foreach ($entries as $entry) {
                if (is_array($entry) && isset($entry[$metric]) && (float) $entry[$metric] > 0) {
                    $values[] = (float) $entry[$metric];
                }
            }
            sort($values, SORT_NUMERIC);
            $index = (int) ceil(count($values) * 0.75) - 1;
            $result[$metric . '_p75'] = $values === [] ? 0 : round($values[$index], 3);
        }
        return $result;
    }

    /** @return array{checks: int, availability: float, last_status: int} */
    private function getUptimeStats(): array
    {
        $history = get_option('wpsc_uptime_history', []);
        $history = is_array($history) ? $history : [];
        $success = 0;
        $status = 0;
        foreach ($history as $item) {
            $status = (int) ($item['status'] ?? 0);
            if ($status >= 200 && $status < 400) {
                $success++;
            }
        }
        return [
            'checks' => count($history),
            'availability' => $history === [] ? 0.0 : round($success / count($history) * 100, 3),
            'last_status' => $status,
        ];
    }
}
