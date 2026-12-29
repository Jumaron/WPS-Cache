<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

/** Register cron callbacks without loading their workers on ordinary page requests. */
final class CronHooks
{
    public const string PRELOAD = 'wpsc_scheduled_preload';
    public const string PRELOAD_BATCH = 'wpsc_preload_batch';
    public const string CACHE = 'wpsc_cache_cleanup';
    public const string CACHE_BATCH = 'wpsc_cache_cleanup_batch';
    public const string DATABASE = 'wpsc_db_cleanup';
    public const string DATABASE_BATCH = 'wpsc_db_cleanup_batch';
    public const string GRAVATARS = 'wpsc_gravatar_fetch';
}
