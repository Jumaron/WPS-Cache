<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Media;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Scheduling\CronHooks;

/** Cold avatars never wait on an outbound HTTP request during page rendering. */
final class GravatarCache implements Module
{
    private const string QUEUE = 'wpsc_gravatar_queue';
    private const int MAX_BYTES = 2_097_152;
    private const array TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    /** @var array<string, string> */
    private array $pending = [];
    /** @var array<string, string> */
    private array $resolved = [];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function id(): string
    {
        return 'gravatars';
    }

    public function boot(): void
    {
        if ($this->settings->enabled('gravatar_local_cache')) {
            add_filter('get_avatar_url', [$this, 'localize'], 20, 3);
            add_action(CronHooks::GRAVATARS, [$this, 'fetch']);
        }
    }

    private function accepts(string $url): bool
    {
        return strlen($url) <= 2048 && !str_contains($url, '\\')
            && preg_match('~^https?://(?:(?:secure|www|[0-2])\.)?gravatar\.com/avatar/\S+$~iD', $url) === 1;
    }

    public function localize(string $url, mixed $idOrEmail = null, array $args = []): string
    {
        if (isset($this->resolved[$url])) {
            return $this->resolved[$url];
        }
        if (!$this->accepts($url)) {
            return $url;
        }
        $key = hash('sha256', $url);
        $local = $url;
        foreach (self::TYPES as $extension) {
            $file = "$key.$extension";
            $path = WPSC_CACHE_DIR . 'gravatars/' . $file;
            $mtime = @filemtime($path);
            if ($mtime !== false && !is_link($path)) {
                $local = content_url('/cache/wps-cache/gravatars/' . $file);
                if ($mtime > time() - 7 * DAY_IN_SECONDS) {
                    return $this->resolved[$url] = $local;
                }
                break;
            }
        }
        if (!$this->pending) {
            add_action('shutdown', [$this, 'enqueue']);
        }
        if (count($this->pending) < 128) {
            $this->pending[$key] = $url;
        }
        return $this->resolved[$url] = $local;
    }

    public function enqueue(): void
    {
        $queue = (array) get_option(self::QUEUE, []);
        $pending = array_slice($queue + $this->pending, 0, 128, true);
        $this->pending = [];
        if ($pending && $pending !== $queue) {
            update_option(self::QUEUE, $pending, false);
        }
        if ($pending && !wp_next_scheduled(CronHooks::GRAVATARS)) {
            wp_schedule_single_event(time() + 1, CronHooks::GRAVATARS);
        }
    }

    public function fetch(): void
    {
        $queue = (array) get_option(self::QUEUE, []);
        $done = [];
        foreach (array_slice($queue, 0, 6, true) as $key => $url) {
            $done[$key] = true;
            if (!is_string($url) || !$this->accepts($url) || hash('sha256', $url) !== $key) {
                continue;
            }
            $response = wp_safe_remote_get(preg_replace('~^http:~i', 'https:', $url) ?? $url, [
                'timeout' => 3, 'redirection' => 2, 'limit_response_size' => self::MAX_BYTES + 1,
            ]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }
            $body = wp_remote_retrieve_body($response);
            if ($body === '' || strlen($body) > self::MAX_BYTES) {
                continue;
            }
            $image = @getimagesizefromstring($body);
            $type = is_array($image) ? $image['mime'] : '';
            if (!isset(self::TYPES[$type])) {
                continue;
            }
            $prefix = WPSC_CACHE_DIR . 'gravatars/' . $key . '.';
            if (AtomicFileWriter::cache($prefix . self::TYPES[$type], $body)) {
                foreach (self::TYPES as $mime => $suffix) {
                    if ($mime !== $type && is_file($prefix . $suffix)) {
                        @unlink($prefix . $suffix);
                    }
                }
            }
        }
        $remaining = array_diff_key((array) get_option(self::QUEUE, []), $done);
        if (!$remaining) {
            delete_option(self::QUEUE);
        } else {
            update_option(self::QUEUE, $remaining, false);
            if (!wp_next_scheduled(CronHooks::GRAVATARS)) {
                wp_schedule_single_event(time() + 15, CronHooks::GRAVATARS);
            }
        }
    }
}
