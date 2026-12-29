<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

/** Resolve enqueued assets against the site's actual filesystem root. */
final readonly class LocalAssetPath
{
    private string $site;
    private string $sitePath;
    private string $scheme;
    private string $root;

    public function __construct()
    {
        $this->site = rtrim(site_url(), '/');
        $this->sitePath = (string) parse_url($this->site, PHP_URL_PATH);
        $this->scheme = (string) parse_url($this->site, PHP_URL_SCHEME);
        $this->root = rtrim(realpath(ABSPATH) ?: ABSPATH, '/\\') . DIRECTORY_SEPARATOR;
    }

    public function resolve(string $source, string $extension): ?string
    {
        if (str_starts_with($source, '//')) {
            $source = $this->scheme . ':' . $source;
        }
        $prefix = str_starts_with($source, '/') ? $this->sitePath : $this->site;
        if (!str_starts_with($source, $prefix . '/')) {
            return null;
        }
        $relative = substr($source, strlen($prefix) + 1);
        $relative = rawurldecode(substr($relative, 0, strcspn($relative, '?#')));
        if (str_contains($relative, "\0") || str_contains($relative, '..') || str_contains($relative, '\\')
            || !str_ends_with(strtolower($relative), '.' . $extension)) {
            return null;
        }
        $path = realpath($this->root . $relative);

        return $path !== false && str_starts_with($path, $this->root)
            && str_ends_with(strtolower($path), '.' . $extension) && is_file($path) ? $path : null;
    }
}
