<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Scheduling;

use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Scheduling\Intervals;
use WPSCache\Scheduling\MaintenanceScheduler;
use WPSCache\Tests\Framework\TestCase;

final class IntervalsTest extends TestCase
{
    public function testAddsWeeklyAndMonthlyIntervalsWithoutOverwritingExistingOnes(): void
    {
        $intervals = new Intervals();
        $result = $intervals->addIntervals([
            'weekly' => ['interval' => 123, 'display' => 'Existing'],
        ]);

        $this->assertSame(123, $result['weekly']['interval']);
        $this->assertSame(30 * DAY_IN_SECONDS, $result['monthly']['interval']);
    }

    public function testUnchangedIntervalsKeepTheirOriginalNextRun(): void
    {
        Intervals::schedule('job', 'daily', 42);
        Intervals::schedule('job', 'daily', 91);
        $this->assertSame(42, wp_next_scheduled('job'));
        Intervals::schedule('job', 'hourly', 102);
        $this->assertSame(102, wp_next_scheduled('job'));
        Intervals::schedule('job', 'disabled', 0);
        $this->assertFalse(wp_next_scheduled('job'));
    }

    public function testOneShotEventsCannotSurviveDisablingARecurringHook(): void
    {
        wp_schedule_single_event(42, 'job');
        Intervals::schedule('job', 'disabled', 0);
        $this->assertFalse(wp_next_scheduled('job'));
    }

    public function testMaintenancePreservesSchedulesAndCancelsContinuations(): void
    {
        $scheduler = new MaintenanceScheduler(new DatabaseOptimizer([]));
        $scheduler->scheduleCacheCleanup();
        $this->assertSame('daily', wp_get_schedule(MaintenanceScheduler::CACHE_HOOK));
        $scheduler->updateDatabaseSchedule(['db_schedule' => 'weekly']);
        $this->assertSame(current_datetime()->modify('tomorrow midnight')->getTimestamp(), wp_next_scheduled(MaintenanceScheduler::DATABASE_HOOK));
        wp_schedule_single_event(43, MaintenanceScheduler::DATABASE_BATCH_HOOK);
        wp_schedule_single_event(44, MaintenanceScheduler::CACHE_BATCH_HOOK);
        update_option('wpsc_cache_cleanup_cursor', ['root' => 1]);
        $scheduler->updateDatabaseSchedule(['db_schedule' => 'disabled']);
        $this->assertFalse(wp_next_scheduled(MaintenanceScheduler::DATABASE_BATCH_HOOK));
        $scheduler->unschedule();
        $this->assertSame([], \WPTestState::$scheduled);
        $this->assertFalse(get_option('wpsc_cache_cleanup_cursor'));
    }
}
