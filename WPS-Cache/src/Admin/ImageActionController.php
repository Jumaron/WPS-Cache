<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use Throwable;
use WPSCache\Optimization\Media\AttachmentBatch;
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
        $this->authorize();
        $page = max(1, min(10000000, (int) ($_POST['page'] ?? 1)));
        $after = max(0, (int) ($_POST['after'] ?? 0));
        $total = $after === 0 ? AttachmentBatch::total() : null;
        try {
            $ids = AttachmentBatch::after($after, 101, ($page - 1) * 100);
        } catch (\RuntimeException $error) {
            wp_send_json_error($error->getMessage(), 500);
        }
        wp_send_json_success([
            'ids' => array_slice($ids, 0, 100),
            'more' => isset($ids[100]),
            'page' => $page,
            'pages' => $total === null ? null : max(1, (int) ceil($total / 100)),
            'total' => $total,
        ]);
    }

    public function optimize(): void
    {
        [$id, $file] = $this->attachment();
        try {
            $result = $this->optimizer->optimizeFile($file, $id);
            if ($result['success']) {
                $this->optimizer->refreshAttachment($id, $file);
            }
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
        $this->optimizer->refreshAttachment($id, $file);
        wp_send_json_success('Original restored.');
    }

    /** @return array{int, string} */
    private function attachment(): array
    {
        $this->authorize();
        $submitted = $_POST['id'] ?? null;
        $id = is_scalar($submitted) ? absint($submitted) : 0;
        if ($id === 0 || !current_user_can('edit_post', $id) || get_post_type($id) !== 'attachment') {
            wp_send_json_error('Unauthorized', 403);
        }
        $file = get_attached_file($id);
        if (!is_string($file) || $file === '') {
            wp_send_json_error('Attachment file not found.', 404);
        }
        return [$id, $file];
    }

    private function authorize(): void
    {
        AdminRequest::authorizeAjax('upload_files');
        $lock = \WPSCache\Config\FeatureConflicts::detect()['image_optimize_upload'] ?? null;
        if ($lock !== null) {
            wp_send_json_error($lock, 409);
        }
    }
}
