<?php

declare(strict_types=1);

namespace WPSCache\Monitoring;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Scheduling\Intervals;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Privacy-conscious local RUM and loopback availability monitoring. */
final readonly class PerformanceMonitor implements Module
{
    public const UPTIME_HOOK = 'wpsc_uptime_check';

    public function __construct(private Settings $settings)
    {
    }

    public function id(): string
    {
        return 'performance-monitor';
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
        if ($this->settings->enabled('rum_enable')) {
            add_action('wp_footer', [$this, 'renderBeacon'], PHP_INT_MAX);
        }
        add_action(self::UPTIME_HOOK, [$this, 'checkUptime']);
        add_action('wpscac_settings_updated', [$this, 'updateSchedule'], 30, 1);
        if ($this->settings->enabled('uptime_monitor') && !wp_next_scheduled(self::UPTIME_HOOK)) {
            wp_schedule_event(time() + 300, $this->settings->string('uptime_interval'), self::UPTIME_HOOK);
        }
    }

    /** @param array<string, mixed> $settings */
    public function updateSchedule(array $settings): void
    {
        $interval = ($settings['uptime_interval'] ?? '') === 'daily' ? 'daily' : 'hourly';
        Intervals::schedule(self::UPTIME_HOOK, empty($settings['uptime_monitor']) ? 'disabled' : $interval, time() + 300);
    }

    public function registerRoutes(): void
    {
        register_rest_route('wps-cache/v1', '/rum', [
            'methods' => 'POST',
            'callback' => [$this, 'recordRum'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('wps-cache/v1', '/lab', [
            'methods' => 'GET',
            'callback' => [$this, 'runLabTest'],
            'permission_callback' => static fn(): bool => current_user_can('manage_options'),
        ]);
    }

    public function renderBeacon(): void
    {
        if (is_user_logged_in()) {
            return;
        }
        $endpoint = add_query_arg('token', $this->rumToken(), rest_url('wps-cache/v1/rum'));
        ?>
<script id="wpsc-rum">(() => {
    if (!navigator.sendBeacon || !window.PerformanceObserver || document.hidden || Math.random() >= .1) return;
    const sample = {url: location.pathname};
    const local = src => src && src.length <= 2048 && src.startsWith(location.origin + '/') ? src.split(/[?#]/, 1)[0] : '';
    const slow = [], ids = new Set();
    let start = 0, last = 0, score = 0, sent = false;
    function measure(entries) {
        for (const e of entries) {
            if (e.entryType === 'largest-contentful-paint') {
                sample.lcp = e.startTime;
                sample.lcp_url = local(e.url || e.element?.currentSrc || e.element?.src);
            } else if (e.entryType === 'layout-shift' && !e.hadRecentInput) {
                if (!score || e.startTime - last >= 1000 || e.startTime - start >= 5000) {
                    start = e.startTime;
                    score = 0;
                }
                last = e.startTime;
                score += e.value;
                sample.cls = Math.max(sample.cls || 0, score);
            } else if (e.entryType === 'event' && e.interactionId) {
                if (!performance.interactionCount && ids.size < 450) ids.add(e.interactionId);
                if (slow.length === 10 && e.duration <= slow[9].duration) continue;
                const match = slow.find(item => item.id === e.interactionId);
                if (match) match.duration = Math.max(match.duration, e.duration);
                else slow.push({id: e.interactionId, duration: e.duration});
                slow.sort((a, b) => b.duration - a.duration);
                if (slow.length > 10) slow.pop();
            }
        }
    }
    const observer = new PerformanceObserver(list => measure(list.getEntries()));
    for (const type of ['largest-contentful-paint', 'layout-shift', 'event']) {
        if (!PerformanceObserver.supportedEntryTypes?.includes(type)) continue;
        observer.observe(type === 'event' ? {type, buffered: true, durationThreshold: 16} : {type, buffered: true});
        if (type === 'layout-shift') sample.cls = 0;
    }
    addEventListener('load', () => {
        if (sent || scrollY > 0) return;
        const images = new Set();
        for (let i = 0; i < Math.min(document.images.length, 100) && images.size < 20; i++) {
            const image = document.images[i], url = local(image.currentSrc || image.src);
            if (!url || images.has(url)) continue;
            const r = image.getBoundingClientRect();
            if (r.width && r.height && r.bottom > 0 && r.top < innerHeight && r.right > 0 &&
                r.left < innerWidth && getComputedStyle(image).visibility === 'visible') images.add(url);
        }
        sample.above_fold = [...images];
    }, {once: true});
    function send() {
        if (sent) return;
        sent = true;
        measure(observer.takeRecords());
        observer.disconnect();
        if (slow.length) {
            const skip = Math.floor((performance.interactionCount || ids.size) / 50);
            sample.inp = slow[Math.min(skip, slow.length - 1)].duration;
        }
        const nav = performance.getEntriesByType('navigation')[0];
        if (nav?.responseStart) sample.ttfb = nav.responseStart - nav.startTime;
        if (!sample.lcp && !sample.inp && !sample.ttfb && sample.cls == null) return;
        navigator.sendBeacon(<?php echo wp_json_encode($endpoint, JSON_HEX_TAG | JSON_HEX_AMP); ?>, new Blob([JSON.stringify(sample)], {type: 'application/json'}));
    }
    document.addEventListener('visibilitychange', () => { if (document.hidden) send(); });
    addEventListener('pagehide', send, {once: true});
})();</script>
        <?php
    }

    public function recordRum(mixed $request): mixed
    {
        if (!$this->settings->enabled('rum_enable')) {
            return new \WP_Error('disabled', 'RUM collection is disabled.', ['status' => 404]);
        }
        $token = is_object($request) && method_exists($request, 'get_param') ? $request->get_param('token') : null;
        if (!is_string($token) || !hash_equals($this->rumToken(), $token)) {
            return new \WP_Error('invalid_token', 'Invalid RUM token.', ['status' => 403]);
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
        if ($origin !== '' && !(new SameOriginUrlGuard(home_url('/')))->allows($origin)) {
            return new \WP_Error('invalid_origin', 'Cross-origin RUM submission denied.', ['status' => 403]);
        }
        $rateKey = 'wpsc_rum_rate_' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), wp_salt('nonce'));
        $rate = (int) get_transient($rateKey);
        if ($rate >= 30) {
            return new \WP_Error('rate_limited', 'RUM submission rate exceeded.', ['status' => 429]);
        }
        set_transient($rateKey, $rate + 1, MINUTE_IN_SECONDS);
        $payload = method_exists($request, 'get_json_params') ? $request->get_json_params() : [];
        if (!is_array($payload) || !(new RumStore($this->settings))->record($payload)) {
            return new \WP_Error('invalid_sample', 'No valid measurements received.', ['status' => 400]);
        }
        return rest_ensure_response(['stored' => true]);
    }

    public function checkUptime(): void
    {
        if (!$this->settings->enabled('uptime_monitor')) {
            return;
        }
        $start = microtime(true);
        $response = wp_safe_remote_get(home_url('/'), [
            'timeout' => 15, 'redirection' => 2, 'limit_response_size' => 1024,
            'headers' => ['User-Agent' => 'WPS-Cache-Uptime/' . WPSC_VERSION, 'Accept-Encoding' => 'identity'],
        ]);
        $status = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        $duration = (int) round((microtime(true) - $start) * 1000);
        $history = get_option('wpsc_uptime_history', []);
        $history = is_array($history) ? $history : [];
        $history[] = ['time' => time(), 'status' => $status, 'duration_ms' => $duration];
        update_option('wpsc_uptime_history', array_slice($history, -1000), false);
        $heartbeat = $this->settings->string('uptime_heartbeat_url');
        if (str_starts_with($heartbeat, 'https://')) {
            wp_safe_remote_post($heartbeat, [
                'timeout' => 5,
                'redirection' => 0,
                'blocking' => false,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => wp_json_encode(['status' => $status, 'duration_ms' => $duration, 'checked_at' => gmdate(DATE_ATOM)]),
            ]);
        }
    }

    public function runLabTest(): mixed
    {
        if ($this->settings->string('pagespeed_api_key') !== '') {
            return (new PageSpeedInsights($this->settings))->run();
        }
        $url = home_url('/');
        $result = $this->measureHomepage($url, 20);
        if (is_wp_error($result)) {
            return $result;
        }
        // A successful miss may have populated the cache. Verify once within the
        // original time budget and keep both observations, including a second MISS.
        if ($result['status'] === 200 && $result['cache_status'] === 'MISS') {
            $remaining = 20 - (int) ceil($result['total_ms'] / 1000);
            if ($remaining > 0) {
                $repeat = $this->measureHomepage($url, $remaining);
                if (is_wp_error($repeat)) {
                    $result['repeat_error'] = $repeat->get_error_message();
                } elseif ($repeat['status'] !== 200) {
                    $result['repeat_error'] = sprintf('Repeat request returned HTTP %d.', $repeat['status']);
                    $result['failed_repeat'] = $repeat;
                } else {
                    $result = $repeat + ['initial' => $result];
                }
            }
        }
        $result['scope'] = 'HTTP loopback timing. Visitor measurements come from browser samples.';
        return rest_ensure_response($result);
    }

    private function measureHomepage(string $url, int $timeout): array|\WP_Error
    {
        $start = hrtime(true);
        $response = wp_safe_remote_get($url, [
            'timeout' => $timeout,
            'redirection' => 2,
            'user-agent' => 'WPS-Cache-Lab/' . WPSC_VERSION,
        ]);
        $elapsed = (int) round((hrtime(true) - $start) / 1e6);
        if (is_wp_error($response)) {
            return new \WP_Error('request_failed', $response->get_error_message(), ['status' => 502]);
        }
        $header = wp_remote_retrieve_header($response, 'x-wps-cache');
        return [
            'status' => (int) wp_remote_retrieve_response_code($response),
            'total_ms' => $elapsed,
            'bytes' => strlen((string) wp_remote_retrieve_body($response)),
            'cache_status' => is_string($header) ? strtoupper(trim($header)) : '',
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function parsePageSpeedResult(array $payload, string $strategy): array
    {
        return PageSpeedInsights::parse($payload, $strategy);
    }

    private function rumToken(): string
    {
        return hash_hmac('sha256', 'rum|' . home_url('/'), wp_salt('nonce'));
    }
}
