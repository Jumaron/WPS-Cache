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
            "Automatic cleanup",
            "Choose when to run the selected tasks. Save changes to update the schedule.",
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
            "clock",
        );

        $renderer->renderCard(
            "Cleanup tasks",
            "Run selected tasks now or save them for scheduled cleanup. Deletions are permanent.",
            static function () use ($renderer, $stats): void {
                ?>
                <div class="wpsc-cleanup-actions">
                    <button type="button" id="wpsc-db-toggle-all" class="wpsc-btn-secondary">
                        <span class="dashicons dashicons-yes" aria-hidden="true"></span> Select all
                    </button>
                    <button type="button" id="wpsc-db-optimize" class="wpsc-btn-primary" data-loading-text="Optimizing…">
                        <span class="dashicons dashicons-database" aria-hidden="true"></span> Optimize selected
                    </button>
                </div>
                <div id="wpsc-db-status" role="status"></div>
                <?php
                foreach (DatabaseOptimizer::availableItems() as $key => $label) {
                    $count = $stats[$key] ?? 0;
                    $description = match ($key) {
                        'optimize_tables' => "Reported free space is {$count}. Rebuilding WordPress tables can temporarily lock them.",
                        'all_transients' => "Includes unexpired data in this site's database. {$count} stored values.",
                        'expired_transients' => "{$count} expired entries in this site's database.",
                        'trashed_posts' => "{$count} items, including their comments and revisions. Media attachments are excluded.",
                        default => "Count: {$count}",
                    };
                    $renderer->renderToggle('db_clean_' . $key, ucfirst(strtolower($label)), $description, [
                        'class' => 'wpsc-db-checkbox',
                        'data-key' => $key,
                    ]);
                }
            },
            'database',
        );
        $renderer->formEnd();
    }
}
