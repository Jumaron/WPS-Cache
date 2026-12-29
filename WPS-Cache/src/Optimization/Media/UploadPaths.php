<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

/** One WordPress uploads lookup per document, independent of the number of images. */
final readonly class UploadPaths
{
    private string $baseUrl;
    private string $baseDir;

    public function __construct()
    {
        $uploads = wp_get_upload_dir();
        $this->baseUrl = rtrim((string) $uploads['baseurl'], '/');
        $this->baseDir = rtrim((string) $uploads['basedir'], '/\\');
    }

    public function relative(string $url): string
    {
        if ($this->baseUrl === '' || !str_starts_with($url, $this->baseUrl . '/')) {
            return '';
        }
        $relative = substr($url, strlen($this->baseUrl) + 1);
        $relative = rawurldecode(substr($relative, 0, strcspn($relative, '?#')));
        return str_contains($relative, '..') || strpbrk($relative, "\\:\0") !== false ? '' : $relative;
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
        return $origin !== '' && $this->baseUrl !== '' && str_starts_with($url, $this->baseUrl . '/')
            ? $origin . substr($url, strlen($this->baseUrl))
            : $url;
    }
}
