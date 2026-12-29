<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

/** One WordPress uploads lookup per document, independent of the number of images. */
final readonly class UploadPaths
{
    private string $baseUrl;
    private string $baseDir;
    private string $basePath;

    public function __construct()
    {
        $uploads = wp_get_upload_dir();
        $this->baseUrl = rtrim((string) $uploads['baseurl'], '/');
        $this->baseDir = rtrim((string) $uploads['basedir'], '/\\');
        $this->basePath = (string) parse_url($this->baseUrl, PHP_URL_PATH);
    }

    public function relative(string $url): string
    {
        $prefix = str_starts_with($url, '/') ? $this->basePath : $this->baseUrl;
        if ($prefix === '' || !str_starts_with($url, $prefix . '/')) {
            return '';
        }
        $relative = substr($url, strlen($prefix) + 1);
        $relative = rawurldecode(substr($relative, 0, strcspn($relative, '?#')));
        return str_starts_with($relative, '/') || str_contains($relative, '..') || strpbrk($relative, "\\:\0") !== false ? '' : $relative;
    }

    public function path(string $url): ?string
    {
        $relative = $this->relative($url);
        return $relative !== '' && $this->baseDir !== ''
            ? $this->baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative)
            : null;
    }

    public function mediaUrl(string $url, string $origin): string
    {
        if ($origin === '' || $this->relative($url) === '') {
            return $url;
        }
        return $origin . (str_starts_with($url, '/') ? $url : $this->basePath . substr($url, strlen($this->baseUrl)));
    }
}
