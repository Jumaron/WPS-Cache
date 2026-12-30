<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

final readonly class PreloadScheduler implements Module
{
    public const string HOOK = CronHooks::PRELOAD;
    public const string BATCH_HOOK = CronHooks::PRELOAD_BATCH;
    private const string QUEUE_OPTION = 'wpsc_preload_queue';
    private const string URLS_OPTION = 'wpsc_preload_urls';
    private const int BATCH_SECONDS = 10;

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
        if ($interval === 'disabled' || !($settings['html_cache'] ?? true)) {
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
        delete_option(self::URLS_OPTION);
    }

    public function runPreload(): void
    {
        $this->run(true);
    }

    public function processBatch(): void
    {
        $this->run(false);
    }

    /** A late recurring job and its continuation can become due on the same visit. */
    private function run(bool $start): void
    {
        if (!$this->settings->enabled('html_cache') || $this->settings->string('preload_interval') === 'disabled') {
            $this->unschedule();
            return;
        }
        if (!is_dir(WPSC_CACHE_DIR) && !CacheDirectory::ensure(WPSC_CACHE_DIR)) {
            return;
        }
        $lock = @fopen(WPSC_CACHE_DIR . 'preload-' . md5(home_url('/')) . '.lock', 'c');
        if (!$lock) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            $queue = get_option(self::QUEUE_OPTION, []);
            if ($start && $queue && wp_next_scheduled(self::BATCH_HOOK) !== false) {
                return;
            }
            // Older versions stored the entire URL list inline with the cursor.
            $urls = $queue['urls'] ?? null;
            if (!is_array($urls) && isset($queue['id'])) {
                $payload = get_option(self::URLS_OPTION, []);
                if (($payload['id'] ?? null) === $queue['id']) {
                    $urls = $payload['urls'] ?? null;
                }
            }
            if (!is_array($urls)) {
                if (!$start) {
                    return;
                }
                $urls = $this->provider->discover();
                $queue = ['cursor' => 0, 'started' => time()];
            }
            if (!isset($queue['id'])) {
                // Write thousands of URLs once. Only the small cursor changes on each tick.
                unset($queue['urls']);
                $queue['id'] = bin2hex(random_bytes(8));
                if (!update_option(self::URLS_OPTION, ['id' => $queue['id'], 'urls' => $urls], false)
                    || !update_option(self::QUEUE_OPTION, $queue, false)) {
                    return;
                }
            }
            $this->warmBatch($queue, $urls);
        } finally {
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $queue @param list<string> $urls */
    private function warmBatch(array $queue, array $urls): void
    {
        $cursor = max(0, (int) ($queue['cursor'] ?? 0));
        $batchSize = max(1, min(500, $this->settings->integer('preload_batch_size')));
        $deadline = hrtime(true) + self::BATCH_SECONDS * 1_000_000_000;
        $client = $this->provider->client();
        $timeout = PreloadClient::isLiteSpeed() ? 5 : 3;
        $end = min(count($urls), $cursor + $batchSize);
        while ($cursor < $end && hrtime(true) < $deadline) {
            $url = $urls[$cursor++] ?? null;
            if (is_string($url)) {
                foreach ($client->warm($url, $timeout) as $status) {
                    if ($status < 200 || $status >= 300) {
                        $queue['failed'] = true;
                    }
                }
            }
        }

        if ($cursor < count($urls)) {
            $queue['cursor'] = $cursor;
            update_option(self::QUEUE_OPTION, $queue, false);
            if (!wp_next_scheduled(self::BATCH_HOOK)) {
                wp_schedule_single_event(time() + 15, self::BATCH_HOOK);
            }
            return;
        }

        delete_option(self::QUEUE_OPTION);
        delete_option(self::URLS_OPTION);
        wp_clear_scheduled_hook(self::BATCH_HOOK);
        if (empty($queue['failed'])) {
            update_option('wpsc_last_preload', current_time('mysql'), false);
        }
    }
}
