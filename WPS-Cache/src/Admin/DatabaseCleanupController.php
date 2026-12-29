<?php

declare(strict_types=1);

namespace WPSCache\Admin;

use Throwable;
use WPSCache\Maintenance\DatabaseOptimizer;

final readonly class DatabaseCleanupController
{
    public function __construct(private DatabaseOptimizer $optimizer)
    {
    }

    public function boot(): void
    {
        add_action('wp_ajax_wpsc_manual_db_cleanup', [$this, 'handle']);
    }

    public function handle(): void
    {
        AdminRequest::authorizeAjax();
        $items = $_POST['items'] ?? [];
        if (!is_array($items)) {
            wp_send_json_error('Invalid input', 400);
        }

        $selected = [];
        foreach ($items as $item) {
            if (is_string($item) && isset(DatabaseOptimizer::ITEMS[$item])) {
                $selected[$item] = true;
            }
        }
        if ($selected === []) {
            wp_send_json_error('No items selected', 400);
        }

        try {
            $count = $this->optimizer->processCleanup(array_keys($selected));
        } catch (Throwable $exception) {
            error_log('[WPS-Cache] Database cleanup failed: ' . $exception->getMessage());
            wp_send_json_error('Cleanup failed.', 500);
        }
        wp_send_json_success(sprintf('Cleaned %d categories of items.', $count));
    }
}
