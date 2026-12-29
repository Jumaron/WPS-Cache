<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

final readonly class PreloadScheduler implements Module
{
    public const string HOOK = 'wpsc_scheduled_preload';
    public const string BATCH_HOOK = 'wpsc_preload_batch';
    private const string QUEUE_OPTION = 'wpsc_preload_queue';

    private Settings $settings;
    private PreloadUrlProvider $provider;

    public function __construct(SameOriginUrlGuard $urlGuard, ?Settings $settings = null)
    {
        $this->settings = $settings ?? new Settings();
        $this->provider = new PreloadUrlProvider($this->settings, $urlGuard);
    }

    public function provider(): PreloadUrlProvider
    {
        return $this->provider;
    }

    public function id(): string
    {
        return 'preload-scheduler';
    }

    public function boot(): void
    {
        add_action(self::HOOK, [$this, 'runPreload']);
        add_action(self::BATCH_HOOK, [$this, 'processBatch']);
    }

    /** @param array<string, mixed> $settings */
    public function updateSchedule(array $settings): void
    {
        $interval = $settings['preload_interval'] ?? 'daily';
        if ($interval === 'disabled') {
            $this->unschedule();
            return;
        }
        Intervals::schedule(self::HOOK, $interval, time() + 10 * MINUTE_IN_SECONDS);
    }

    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
        wp_clear_scheduled_hook(self::BATCH_HOOK);
        delete_option(self::QUEUE_OPTION);
    }

    public function runPreload(): void
    {
        $urls = $this->provider->discover();
        update_option(self::QUEUE_OPTION, ['urls' => $urls, 'cursor' => 0, 'started' => time()], false);
        $this->processBatch();
    }

    public function processBatch(): void
    {
        $queue = get_option(self::QUEUE_OPTION, []);
        if (!is_array($queue) || !is_array($queue['urls'] ?? null)) {
            return;
        }
        $cursor = max(0, (int) ($queue['cursor'] ?? 0));
        $batchSize = max(1, min(500, $this->settings->integer('preload_batch_size')));
        $client = $this->provider->client();
        $batch = array_slice($queue['urls'], $cursor, $batchSize);
        foreach ($batch as $url) {
            if (is_string($url)) {
                $client->warm($url);
            }
        }

        $cursor += count($batch);
        if ($cursor < count($queue['urls'])) {
            $queue['cursor'] = $cursor;
            update_option(self::QUEUE_OPTION, $queue, false);
            if (!wp_next_scheduled(self::BATCH_HOOK)) {
                wp_schedule_single_event(time() + 15, self::BATCH_HOOK);
            }
            return;
        }

        delete_option(self::QUEUE_OPTION);
        update_option('wpsc_last_preload', current_time('mysql'));
    }
}
