<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use Throwable;
use WPSCache\Optimization\Media\ImageOptimizer;

final readonly class ImageActionController
{
    public function __construct(private ImageOptimizer $optimizer)
    {
    }

    public function boot(): void
    {
        add_action('wp_ajax_wpsc_image_batch', [$this, 'batch']);
        add_action('wp_ajax_wpsc_image_optimize', [$this, 'optimize']);
        add_action('wp_ajax_wpsc_image_restore', [$this, 'restore']);
    }

    public function batch(): void
    {
        AdminRequest::authorizeAjax('upload_files');
        $page = max(1, absint($_POST['page'] ?? 1));
        $query = new \WP_Query([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'application/pdf'],
            'posts_per_page' => 100,
            'paged' => $page,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);
        wp_send_json_success([
            'ids' => array_map('intval', $query->posts),
            'page' => $page,
            'pages' => max(1, (int) $query->max_num_pages),
            'total' => (int) $query->found_posts,
        ]);
    }

    public function optimize(): void
    {
        [$id, $file] = $this->attachment();
        try {
            $result = $this->optimizer->optimizeFile($file, $id);
        } catch (Throwable $exception) {
            error_log('[WPS-Cache] Image optimization action failed: ' . $exception->getMessage());
            wp_send_json_error('Image optimization failed safely; the request did not alter plugin configuration.', 500);
        }
        $result['success'] ? wp_send_json_success($result) : wp_send_json_error($result, 422);
    }

    public function restore(): void
    {
        [$id, $file] = $this->attachment();
        try {
            $restored = $this->optimizer->restore($file);
        } catch (Throwable $exception) {
            error_log('[WPS-Cache] Image restore action failed: ' . $exception->getMessage());
            wp_send_json_error('Image restore failed safely.', 500);
        }
        if (!$restored) {
            wp_send_json_error('No WPS Cache backup is available.', 404);
        }
        $metadata = wp_get_attachment_metadata($id);
        $dimensions = @getimagesize($file);
        if (is_array($metadata) && is_array($dimensions)) {
            $metadata['width'] = $dimensions[0];
            $metadata['height'] = $dimensions[1];
            wp_update_attachment_metadata($id, $metadata);
        }
        wp_send_json_success('Original restored.');
    }

    /** @return array{int, string} */
    private function attachment(): array
    {
        AdminRequest::authorizeAjax('upload_files');
        $submitted = $_POST['id'] ?? null;
        $id = is_scalar($submitted) ? absint($submitted) : 0;
        if ($id === 0 || !current_user_can('edit_post', $id)) {
            wp_send_json_error('Unauthorized', 403);
        }
        $file = get_attached_file($id);
        if (!is_string($file) || $file === '') {
            wp_send_json_error('Attachment file not found.', 404);
        }
        return [$id, $file];
    }
}
