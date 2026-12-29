<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Contracts\Module;

final class Intervals implements Module
{
    public function id(): string
    {
        return 'cron-intervals';
    }

    public function boot(): void
    {
        add_filter('cron_schedules', [$this, 'addIntervals']);
    }

    /** Preserve the next run when an unrelated setting changes. */
    public static function schedule(string $hook, string $interval, int $firstRun): void
    {
        $current = wp_get_schedule($hook);
        if ($current === $interval) {
            return;
        }
        // A one-shot event reports no recurrence but can still own the next run.
        if ($current !== false || wp_next_scheduled($hook) !== false) {
            if (wp_clear_scheduled_hook($hook) === false) {
                return;
            }
        }
        if ($interval !== 'disabled') {
            wp_schedule_event($firstRun, $interval, $hook);
        }
    }

    /** @param array<string, array{interval: int, display: string}> $schedules */
    public function addIntervals(array $schedules): array
    {
        // Upgrade reconciliation may ask for schedules before translations are ready.
        $translate = did_action('init') > 0;
        $schedules['weekly'] ??= [
            'interval' => WEEK_IN_SECONDS,
            'display' => $translate ? __('Once Weekly', 'wps-cache') : 'Once Weekly',
        ];
        $schedules['monthly'] ??= [
            'interval' => 30 * DAY_IN_SECONDS,
            'display' => $translate ? __('Once Monthly', 'wps-cache') : 'Once Monthly',
        ];

        return $schedules;
    }
}
