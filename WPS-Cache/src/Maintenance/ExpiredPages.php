<?php

declare(strict_types=1);

namespace WPSCache\Maintenance;

use WPSCache\Cache\Page\PageCache;
use WPSCache\Config\Settings;

/** Incremental collection for the page cache. Never trust a stored filesystem path. */
final class ExpiredPages
{
    private readonly int $cutoff;
    private readonly int $privateCutoff;
    /** @var array<string, true> */
    private array $otherSites = [];
    /** @var array<int, int> */
    private array $offsets = [];

    public function __construct(Settings $settings, private readonly bool $purgeSite = false)
    {
        $grace = max(0, min(86400, $settings->integer('cache_stale_ttl')));
        $now = time();
        $this->cutoff = $now - $settings->cacheLifetime() - $grace;
        $this->privateCutoff = $now - min(300, max(1, $settings->integer('cache_lifetime')));
    }

    /**
     * Resume depth-first by directory positions. Concurrent changes may leave
     * entries for tomorrow's pass. The reader always enforces the actual TTL.
     * @param array<string, mixed> $cursor
     * @return array<string, mixed> Empty when the pass is complete.
     */
    public function sweep(array $cursor = [], int $budget = 10000): array
    {
        $home = parse_url(home_url('/'));
        $host = strtolower($home['host'] ?? '');
        $path = rtrim($home['path'] ?? '', '/') . '/';
        if (!preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*$/D', $host)
            || preg_match('~[\\\\:\x00-\x1f]|/\.\.?/~', $path)) {
            return [];
        }
        if (is_multisite()) {
            // Subdirectory sites share a host and can set a different lifetime.
            $domain = $host . (isset($home['port']) ? ':' . $home['port'] : '');
            $sites = get_sites(['domain' => $domain, 'number' => $this->purgeSite ? 0 : 1001, 'update_site_meta_cache' => false]);
            if (!$this->purgeSite && count($sites) > 1000) {
                return [];
            }
            foreach ($sites as $site) {
                if ($site->path !== $path) {
                    $this->otherSites[strtolower($site->path)] = true;
                }
            }
        }

        $this->offsets = is_array($cursor['offsets'] ?? null) ? $cursor['offsets'] : [];
        $roots = [WPSC_CACHE_DIR . 'html', PageCache::privateDirectory()];
        foreach ($roots as $index => $root) {
            if ($root === null || $index < (int) ($cursor['root'] ?? 0)) {
                continue;
            }
            $dir = rtrim($root, '/\\');
            if (is_link($dir) || !is_dir($dir)) {
                $this->offsets = [];
                continue;
            }
            foreach (explode('/', $host . rtrim($path, '/')) as $part) {
                $dir .= '/' . $part;
                if (is_link($dir) || !is_dir($dir)) {
                    $this->offsets = [];
                    continue 2;
                }
            }
            if (!$this->walk($dir, $path, $index === 1, 0, $budget)) {
                return ['root' => $index, 'offsets' => $this->offsets];
            }
            $this->offsets = [];
        }
        return [];
    }

    private function walk(string $dir, string $path, bool $private, int $depth, int &$budget): bool
    {
        $handle = @opendir($dir);
        if (!$handle) {
            return true;
        }
        $skip = $offset = max(0, (int) ($this->offsets[$depth] ?? 0));
        $resumingChild = isset($this->offsets[$depth + 1]);
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..' || $skip-- > 0) {
                    continue;
                }
                if (!$resumingChild && --$budget < 0) {
                    $this->offsets[$depth] = $offset;
                    return false;
                }
                $resumingChild = false;
                $file = $dir . '/' . $name;
                if (!is_link($file)) {
                    if (is_dir($file)) {
                        $child = $path . $name . '/';
                        if (!isset($this->otherSites[strtolower($child)]) && !$this->walk($file, $child, $private, $depth + 1, $budget)) {
                            $this->offsets[$depth] = $offset;
                            return false;
                        }
                    } elseif ((!$private || str_contains($name, '-user-')) && PageCache::isVariant($name) && is_file($file)) {
                        $mtime = $this->purgeSite ? 0 : @filemtime($file);
                        if ($mtime !== false && ($this->purgeSite || $mtime < ($private ? $this->privateCutoff : $this->cutoff)) && @unlink($file)) {
                            continue; // Removed entries no longer occupy a directory position.
                        }
                    }
                }
                ++$offset;
            }
            unset($this->offsets[$depth]);
            return true;
        } finally {
            closedir($handle);
        }
    }
}
