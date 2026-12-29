<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Config\SettingsRepository;
use WPSCache\Contracts\Module;
use WPSCache\Maintenance\DatabaseOptimizer;
use WPSCache\Maintenance\ExpiredPages;

final readonly class MaintenanceScheduler implements Module
{
    public const string CACHE_HOOK = CronHooks::CACHE;
    public const string CACHE_BATCH_HOOK = CronHooks::CACHE_BATCH;
    public const string DATABASE_HOOK = CronHooks::DATABASE;
    public const string DATABASE_BATCH_HOOK = CronHooks::DATABASE_BATCH;
    private const string CURSOR = 'wpsc_cache_cleanup_cursor';

    public function __construct(private DatabaseOptimizer $databaseOptimizer)
    {
    }

    public function id(): string
    {
        return 'maintenance-scheduler';
    }

    public function boot(): void
    {
        $clean = static fn() => self::cleanupCache((new SettingsRepository())->load());
        add_action(self::CACHE_HOOK, $clean);
        add_action(self::CACHE_BATCH_HOOK, $clean);
        add_action(self::DATABASE_HOOK, [$this->databaseOptimizer, 'runScheduledCleanup']);
        add_action(self::DATABASE_BATCH_HOOK, [$this->databaseOptimizer, 'runScheduledCleanup']);
    }

    public function scheduleCacheCleanup(): void
    {
        Intervals::schedule(self::CACHE_HOOK, 'daily', time() + DAY_IN_SECONDS);
    }

    /** A daily maintenance pass must leave fresh pages and other cache layers alone. */
    public static function cleanupCache(Settings $settings): void
    {
        $cursor = get_option(self::CURSOR, []);
        $next = (new ExpiredPages($settings))->sweep(is_array($cursor) ? $cursor : []);
        if ($next === []) {
            delete_option(self::CURSOR);
            return;
        }
        update_option(self::CURSOR, $next, false);
        if (wp_next_scheduled(self::CACHE_BATCH_HOOK) === false) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CACHE_BATCH_HOOK);
        }
    }

    /** @param array<string, mixed> $settings */
    public function updateDatabaseSchedule(array $settings): void
    {
        $interval = (string) ($settings['db_schedule'] ?? 'disabled');
        $firstRun = $interval === 'disabled' ? 0 : current_datetime()->modify('tomorrow midnight')->getTimestamp();
        Intervals::schedule(self::DATABASE_HOOK, $interval, $firstRun);
        if ($interval === 'disabled') {
            wp_clear_scheduled_hook(self::DATABASE_BATCH_HOOK);
        }
    }

    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CACHE_HOOK);
        wp_clear_scheduled_hook(self::CACHE_BATCH_HOOK);
        delete_option(self::CURSOR);
        wp_clear_scheduled_hook(self::DATABASE_HOOK);
        wp_clear_scheduled_hook(self::DATABASE_BATCH_HOOK);
    }
}
