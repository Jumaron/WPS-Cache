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
        $endpoint = add_query_arg('token', $this->rumToken(), rest_url('wps-cache/v1/rum'));
        ?>
        <script id="wpsc-rum">(()=>{if(!navigator.sendBeacon||!window.PerformanceObserver||Math.random()>.1)return;let m={url:location.pathname},f=l=>l.getEntries().forEach(e=>{if(e.entryType==='largest-contentful-paint'){m.lcp=e.startTime;m.lcp_url=e.element&&(e.element.currentSrc||e.element.src)||''}if(e.entryType==='layout-shift'&&!e.hadRecentInput)m.cls=(m.cls||0)+e.value;if(e.entryType==='event')m.inp=Math.max(m.inp||0,e.duration)});['largest-contentful-paint','layout-shift','event'].forEach(t=>{try{new PerformanceObserver(f).observe({type:t,buffered:true,durationThreshold:40})}catch(e){}});addEventListener('load',()=>setTimeout(()=>{let n=performance.getEntriesByType('navigation')[0];if(n)m.ttfb=n.responseStart;m.above_fold=[...document.images].filter(i=>{let r=i.getBoundingClientRect(),s=getComputedStyle(i);return r.bottom>=0&&r.top<=innerHeight&&r.width>0&&r.height>0&&s.display!=='none'&&s.visibility!=='hidden'}).slice(0,20).map(i=>i.currentSrc||i.src);navigator.sendBeacon(<?php echo wp_json_encode($endpoint); ?>,new Blob([JSON.stringify(m)],{type:'application/json'}))},0),{once:true})})();</script>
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
        $payload = is_array($payload) ? $payload : [];
        (new RumStore($this->settings))->record($payload);
        return rest_ensure_response(['stored' => true]);
    }

    public function checkUptime(): void
    {
        if (!$this->settings->enabled('uptime_monitor')) {
            return;
        }
        $start = microtime(true);
        $response = wp_safe_remote_get(home_url('/'), ['timeout' => 15, 'redirection' => 2, 'headers' => ['User-Agent' => 'WPS-Cache-Uptime/' . WPSC_VERSION]]);
        $status = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        $duration = (int) round((microtime(true) - $start) * 1000);
        $history = get_option('wpsc_uptime_history', []);
        $history = is_array($history) ? $history : [];
        $history[] = ['time' => time(), 'status' => $status, 'duration_ms' => $duration];
        update_option('wpsc_uptime_history', array_slice($history, -1000), false);
        $heartbeat = $this->settings->string('uptime_heartbeat_url');
        if ($heartbeat !== '') {
            wp_safe_remote_post($heartbeat, [
                'timeout' => 5,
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
        $start = microtime(true);
        $response = wp_safe_remote_get(home_url('/'), ['timeout' => 20, 'redirection' => 2, 'headers' => ['Cache-Control' => 'no-cache', 'User-Agent' => 'WPS-Cache-Lab/' . WPSC_VERSION]]);
        if (is_wp_error($response)) {
            return new \WP_Error('request_failed', $response->get_error_message(), ['status' => 502]);
        }
        return rest_ensure_response([
            'status' => wp_remote_retrieve_response_code($response),
            'total_ms' => (int) round((microtime(true) - $start) * 1000),
            'bytes' => strlen((string) wp_remote_retrieve_body($response)),
            'cache_status' => wp_remote_retrieve_header($response, 'x-wps-cache'),
            'scope' => 'HTTP loopback timing; browser rendering metrics come from RUM.',
        ]);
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
