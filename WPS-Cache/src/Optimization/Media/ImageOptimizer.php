<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;

/** WordPress hooks, attachment metadata and the queue. Load codecs only for actual image work. */
final class ImageOptimizer implements Module
{
    private const BACKGROUND_CURSOR_OPTION = 'wpsc_image_background_cursor';
    public const BACKGROUND_HOOK = 'wpsc_image_background_optimize';

    private ?ImageProcessor $processor = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    public function id(): string
    {
        return 'images';
    }

    public function boot(): void
    {
        if ($this->settings->enabled('image_optimize_upload')) {
            add_filter('wp_generate_attachment_metadata', [$this, 'optimizeAttachment'], 30, 2);
        }
        add_filter('wpsc_image_optimizer_capabilities', [$this, 'capabilities']);
        add_action(self::BACKGROUND_HOOK, [$this, 'optimizeBackgroundBatch']);
        add_action('delete_attachment', [$this, 'deleteGeneratedFiles']);
        add_action('wpscac_settings_updated', [$this, 'updateBackgroundSchedule'], 35, 1);
        if ($this->settings->enabled('image_background_optimization') && is_admin()) {
            $this->scheduleBackgroundBatch();
        }
    }

    /** @param array<string, mixed> $settings */
    public function updateBackgroundSchedule(array $settings): void
    {
        wp_clear_scheduled_hook(self::BACKGROUND_HOOK);
        if (!empty($settings['image_background_optimization'])) {
            $this->scheduleBackgroundBatch();
        } else {
            update_option(self::BACKGROUND_CURSOR_OPTION, 0, false);
        }
    }

    private function scheduleBackgroundBatch(): void
    {
        $cursor = get_option(self::BACKGROUND_CURSOR_OPTION, null);
        if ($cursor === null) {
            update_option(self::BACKGROUND_CURSOR_OPTION, 0, false);
        }
        if ($cursor !== -1 && $cursor !== '-1' && !wp_next_scheduled(self::BACKGROUND_HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::BACKGROUND_HOOK);
        }
    }

    public function optimizeBackgroundBatch(): void
    {
        if (!$this->settings->enabled('image_background_optimization')) {
            return;
        }
        if (!is_dir(WPSC_CACHE_DIR) && !CacheDirectory::ensure(WPSC_CACHE_DIR)) {
            return;
        }
        $lock = @fopen(WPSC_CACHE_DIR . 'images-' . md5(home_url('/')) . '.lock', 'c');
        if (!$lock) {
            return;
        }
        try {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                $this->processBackgroundBatch();
            }
        } finally {
            fclose($lock);
        }
    }

    private function processBackgroundBatch(): void
    {
        $cursor = get_option(self::BACKGROUND_CURSOR_OPTION, 0);
        // Convert a saved offset from an earlier release on the first successful batch.
        $offset = is_array($cursor) ? 0 : (int) $cursor;
        if ($offset < 0) {
            return;
        }
        $after = is_array($cursor) ? (int) ($cursor['after'] ?? 0) : 0;
        $batchSize = max(1, min(100, $this->settings->integer('image_background_batch_size')));
        $ids = AttachmentBatch::after($after, $batchSize + 1, $offset);
        if ($ids !== []) {
            update_meta_cache('post', $ids);
        }
        $deadline = hrtime(true) + 15_000_000_000;
        foreach ($ids as $position => $attachmentId) {
            if ($position === $batchSize || ($position > 0 && hrtime(true) >= $deadline)) {
                return;
            }
            $metadata = wp_get_attachment_metadata($attachmentId);
            if (is_array($metadata)) {
                $updated = $this->optimizeAttachment($metadata, $attachmentId);
                if ($updated !== $metadata) {
                    wp_update_attachment_metadata($attachmentId, $updated);
                }
            }
            update_option(self::BACKGROUND_CURSOR_OPTION, ['after' => $attachmentId], false);
        }
        update_option(self::BACKGROUND_CURSOR_OPTION, -1, false);
        wp_clear_scheduled_hook(self::BACKGROUND_HOOK);
    }

    /** @param array<string, mixed> $metadata @return array<string, mixed> */
    public function optimizeAttachment(array $metadata, int $attachmentId): array
    {
        $original = function_exists('get_attached_file') ? get_attached_file($attachmentId) : false;
        if (is_string($original) && $original !== '') {
            $this->optimizeFile($original, $attachmentId);
            $metadata = $this->refreshMetadata($metadata, $original);
        }
        $directory = is_string($original) ? dirname($original) : '';
        $selectedSizes = $this->settings->strings('image_optimize_sizes');
        foreach ((array) ($metadata['sizes'] ?? []) as $size => $data) {
            if ($selectedSizes !== [] && !in_array((string) $size, $selectedSizes, true)) {
                continue;
            }
            $file = is_array($data) ? (string) ($data['file'] ?? '') : '';
            if ($directory !== '' && $file !== '') {
                $path = $directory . DIRECTORY_SEPARATOR . basename($file);
                $this->optimizeFile($path, $attachmentId, false);
                $metadata['sizes'][$size] = $this->refreshMetadata($data, $path);
            }
        }
        return $metadata;
    }

    /**
     * WordPress builds srcset width descriptors from each subsize's metadata.
     * Its pre-optimization dimensions may no longer match the delivered bytes.
     *
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    private function refreshMetadata(array $metadata, string $file): array
    {
        clearstatcache(true, $file);
        $dimensions = @getimagesize($file);
        if (is_array($dimensions)) {
            [$metadata['width'], $metadata['height']] = $dimensions;
        }
        $bytes = @filesize($file);
        if ($bytes !== false) {
            $metadata['filesize'] = $bytes;
        }
        return $metadata;
    }

    /** Manual and CLI operations also need correct dimensions and byte counts. */
    public function refreshAttachment(int $id, string $file): void
    {
        $metadata = wp_get_attachment_metadata($id);
        if (is_array($metadata)) {
            $updated = $this->refreshMetadata($metadata, $file);
            if ($updated !== $metadata) {
                wp_update_attachment_metadata($id, $updated);
            }
        }
    }

    public function deleteGeneratedFiles(int $id): void
    {
        $file = get_attached_file($id, true);
        if (!is_string($file) || $file === '') {
            return;
        }
        $metadata = wp_get_attachment_metadata($id, true);
        $paths = [$file => true];
        foreach ((array) ($metadata['sizes'] ?? []) as $size) {
            if (is_array($size) && is_string($size['file'] ?? null) && $size['file'] !== '') {
                $paths[dirname($file) . DIRECTORY_SEPARATOR . basename($size['file'])] = true;
            }
        }
        foreach ($paths as $path => $_) {
            $this->processor()->deleteGeneratedFiles($path);
        }
    }

    private function processor(): ImageProcessor
    {
        return $this->processor ??= new ImageProcessor($this->settings);
    }

    /** @return array{success: bool, saved: int, variants: list<string>, message: string} */
    public function optimizeFile(string $file, int $attachmentId = 0, bool $backup = true): array
    {
        return $this->processor()->optimizeFile($file, $attachmentId, $backup);
    }

    public function restore(string $file): bool
    {
        return $this->processor()->restore($file);
    }

    /** @return array<string, bool> */
    public function capabilities(array $capabilities = []): array
    {
        return $this->processor()->capabilities($capabilities);
    }
}
