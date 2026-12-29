<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Maintenance\DatabaseOptimizer;

final readonly class DatabaseTab implements SettingsTab
{
    public function __construct(
        private DatabaseOptimizer $databaseOptimizer,
    ) {
    }

    public function render(SettingsRenderer $renderer): void
    {
        $stats = $this->databaseOptimizer->getStats();

        $renderer->formStart();
        $renderer->renderCard(
            "Automatic Cleanup",
            "Schedule.",
            static function () use ($renderer): void {
                $renderer->renderRadioGroup(
                    "db_schedule",
                    "Frequency",
                    "",
                    [
                        "disabled" => "Disabled",
                        "daily" => "Daily",
                        "weekly" => "Weekly",
                        "monthly" => "Monthly",
                    ],
                );
            },
            "dashicons-calendar",
        );

        $renderer->renderCard(
            "Cleanup Items",
            "Manual or Scheduled.",
            static function () use ($renderer, $stats): void {
                ?>
                <div class="wpsc-cleanup-actions">
                    <button type="button" id="wpsc-db-toggle-all" class="wpsc-btn-secondary">
                        <span class="dashicons dashicons-yes" aria-hidden="true"></span> Select All
                    </button>
                    <button type="button" id="wpsc-db-optimize" class="wpsc-btn-primary" data-loading-text="Optimizing...">
                        <span class="dashicons dashicons-database" aria-hidden="true"></span> Optimize Selected
                    </button>
                </div>
                <div id="wpsc-db-status" role="status"></div>
                <?php
                foreach (DatabaseOptimizer::ITEMS as $key => $label) {
                    $count = $stats[$key] ?? 0;
                    $description = $key === 'optimize_tables' ? "Overhead: {$count}" : "Count: {$count}";
                    $renderer->renderToggle('db_clean_' . $key, $label, $description, [
                        'class' => 'wpsc-db-checkbox',
                        'data-key' => $key,
                    ]);
                }
            },
            'dashicons-list-view',
        );
        $renderer->formEnd();
    }
}
