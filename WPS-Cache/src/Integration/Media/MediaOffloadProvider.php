<?php

declare(strict_types=1);

namespace WPSCache\Integration\Media;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;

/** Provider-neutral media offload lifecycle with attachment URL/srcset rewriting. */
final class MediaOffloadProvider implements Module
{
    private const META_KEY = '_wpsc_offload_manifest';

    private readonly ?S3Storage $storage;

    public function __construct(private readonly Settings $settings)
    {
        $this->storage = $settings->enabled('media_offload_s3') ? new S3Storage($settings) : null;
    }

    public function id(): string
    {
        return 'media-offload';
    }

    public function boot(): void
    {
        if (!$this->settings->enabled('media_offload_provider')) {
            return;
        }
        add_filter('wp_generate_attachment_metadata', [$this, 'offloadAttachment'], 60, 2);
        add_filter('wp_get_attachment_url', [$this, 'attachmentUrl'], 20, 2);
        add_filter('wp_get_attachment_image_src', [$this, 'imageSource'], 20, 2);
        add_filter('wp_calculate_image_srcset', [$this, 'srcset'], 20, 5);
        add_action('delete_attachment', [$this, 'deleteRemote'], 10, 1);
    }

    /** @param array<string, mixed> $metadata @return array<string, mixed> */
    public function offloadAttachment(array $metadata, int $attachmentId): array
    {
        $original = get_attached_file($attachmentId);
        if (!is_string($original) || !is_file($original)) {
            return $metadata;
        }
        $files = [basename($original) => $original];
        $directory = dirname($original);
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            if (is_array($size) && is_string($size['file'] ?? null)) {
                $name = basename($size['file']);
                $files[$name] ??= $directory . DIRECTORY_SEPARATOR . $name;
            }
        }
        $manifest = [];
        $remove = [];
        foreach ($files as $name => $file) {
            if (!is_file($file)) {
                continue;
            }
            $result = apply_filters('wpsc_offload_media_file', null, $file, $attachmentId, $metadata);
            if (!is_array($result)) {
                $result = $this->storage?->upload($file);
            }
            if (!is_array($result)) {
                continue;
            }
            $url = esc_url_raw((string) ($result['url'] ?? ''));
            if ($url === '' || !str_starts_with($url, 'https://')) {
                continue;
            }
            $manifest[$name] = [
                'url' => $url,
                'provider_key' => sanitize_text_field((string) ($result['provider_key'] ?? '')),
                'provider' => sanitize_key((string) ($result['provider'] ?? 'custom')),
            ];
            if ($this->settings->enabled('media_offload_delete_local') && !empty($result['verified']) && $file !== $original) {
                $remove[] = $file;
            }
        }
        if ($manifest !== []) {
            // Retain earlier variants after partial retries. Remove local copies only
            // once the URLs are persisted and WordPress can resolve them.
            $manifest += array_intersect_key($this->manifest($attachmentId), $files);
            if (update_post_meta($attachmentId, self::META_KEY, $manifest) === false
                && $this->manifest($attachmentId) !== $manifest) {
                return $metadata;
            }
            foreach ($remove as $file) {
                @unlink($file);
            }
            do_action('wpsc_media_offloaded', $attachmentId, $manifest);
        }
        return $metadata;
    }

    public function attachmentUrl(string $url, int $attachmentId): string
    {
        $manifest = $this->manifest($attachmentId);
        if ($manifest === []) {
            return $url;
        }
        $entry = $manifest[$this->filename($url)] ?? null;
        return is_array($entry) && is_string($entry['url'] ?? null) ? $entry['url'] : $url;
    }

    /**
     * WordPress builds subsizes by replacing the filename in the full-size URL.
     * After a partial upload the original and a subsize can live on different hosts.
     *
     * @param array{string, int, int, bool}|false $image
     * @return array{string, int, int, bool}|false
     */
    public function imageSource(array|false $image, int $attachmentId): array|false
    {
        if ($image === false || empty($image[3])) {
            return $image;
        }
        $manifest = $this->manifest($attachmentId);
        if ($manifest === []) {
            return $image;
        }
        $name = $this->filename($image[0]);
        $remote = $manifest[$name]['url'] ?? null;
        if (is_string($remote)) {
            $image[0] = $remote;
            return $image;
        }

        $original = get_attached_file($attachmentId);
        if (!is_string($original)) {
            return $image;
        }
        $original = str_replace('\\', '/', $original);
        $full = $manifest[basename($original)]['url'] ?? null;
        if (!is_string($full) || dirname($image[0]) !== dirname($full)) {
            return $image;
        }
        $uploads = wp_get_upload_dir();
        $base = rtrim(str_replace('\\', '/', $uploads['basedir']), '/') . '/';
        if (str_starts_with($original, $base)) {
            $relative = substr($original, strlen($base));
            $directory = dirname($relative);
            $image[0] = rtrim($uploads['baseurl'], '/') . '/' . ($directory === '.' ? '' : $directory . '/') . $name;
        }
        return $image;
    }

    /** @param array<string, array<string, mixed>> $sources @return array<string, array<string, mixed>> */
    public function srcset(array $sources, array $sizeArray, string $imageSrc, array $imageMeta, int $attachmentId): array
    {
        $manifest = $this->manifest($attachmentId);
        if ($manifest === []) {
            return $sources;
        }
        foreach ($sources as &$source) {
            $basename = $this->filename((string) ($source['url'] ?? ''));
            if (is_array($manifest[$basename] ?? null) && is_string($manifest[$basename]['url'] ?? null)) {
                $source['url'] = $manifest[$basename]['url'];
            }
        }
        unset($source);
        return $sources;
    }

    public function deleteRemote(int $attachmentId): void
    {
        $manifest = $this->manifest($attachmentId);
        if ($manifest !== []) {
            do_action('wpsc_delete_offloaded_media', $attachmentId, $manifest);
            if ($this->storage !== null) {
                foreach ($manifest as $entry) {
                    if (is_array($entry) && ($entry['provider'] ?? '') === 's3' && is_string($entry['provider_key'] ?? null) && $entry['provider_key'] !== '') {
                        $this->storage->delete($entry['provider_key']);
                    }
                }
            }
        }
        delete_post_meta($attachmentId, self::META_KEY);
    }

    private function filename(string $url): string
    {
        return basename(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
    }

    /** @return array<string, mixed> */
    private function manifest(int $attachmentId): array
    {
        $manifest = get_post_meta($attachmentId, self::META_KEY, true);
        return is_array($manifest) ? $manifest : [];
    }
}
