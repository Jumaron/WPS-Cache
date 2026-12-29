<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Cache\CacheManager;
use WPSCache\Contracts\Module;
use WPSCache\Maintenance\DatabaseOptimizer;

final readonly class MaintenanceScheduler implements Module
{
    public const string CACHE_HOOK = 'wpsc_cache_cleanup';
    public const string DATABASE_HOOK = 'wpsc_db_cleanup';

    public function __construct(
        private CacheManager $cacheManager,
        private DatabaseOptimizer $databaseOptimizer,
    ) {
    }

    public function id(): string
    {
        return 'maintenance-scheduler';
    }

    public function boot(): void
    {
        add_action(self::CACHE_HOOK, [$this->cacheManager, 'clearAllCaches']);
        add_action(self::DATABASE_HOOK, [$this->databaseOptimizer, 'runScheduledCleanup']);
    }

    public function scheduleCacheCleanup(): void
    {
        if (!wp_next_scheduled(self::CACHE_HOOK)) {
            wp_schedule_event(time(), 'daily', self::CACHE_HOOK);
        }
    }

    /** @param array<string, mixed> $settings */
    public function updateDatabaseSchedule(array $settings): void
    {
        $interval = (string) ($settings['db_schedule'] ?? 'disabled');
        $firstRun = (new \DateTimeImmutable('tomorrow midnight'))->getTimestamp();
        Intervals::schedule(self::DATABASE_HOOK, $interval, $firstRun);
    }

    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CACHE_HOOK);
        wp_clear_scheduled_hook(self::DATABASE_HOOK);
    }
}
