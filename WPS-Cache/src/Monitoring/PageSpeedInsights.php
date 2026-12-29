<?php

declare(strict_types=1);

namespace WPSCache\Monitoring;

use WPSCache\Config\Settings;

final readonly class PageSpeedInsights
{
    public function __construct(private Settings $settings)
    {
    }

    public function run(): mixed
    {
        $endpoint = add_query_arg([
            'url' => home_url('/'),
            'strategy' => $this->settings->string('pagespeed_strategy') === 'desktop' ? 'desktop' : 'mobile',
            'category' => 'performance',
            'key' => $this->settings->string('pagespeed_api_key'),
        ], 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed');
        $response = wp_safe_remote_get($endpoint, ['timeout' => 120, 'redirection' => 0, 'headers' => ['Accept' => 'application/json']]);
        if (is_wp_error($response)) {
            return new \WP_Error('pagespeed_failed', $response->get_error_message(), ['status' => 502]);
        }
        $status = wp_remote_retrieve_response_code($response);
        $payload = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status < 200 || $status >= 300 || !is_array($payload)) {
            $message = is_array($payload) ? (string) ($payload['error']['message'] ?? 'PageSpeed Insights request failed.') : 'PageSpeed Insights returned invalid JSON.';
            return new \WP_Error('pagespeed_failed', $message, ['status' => 502]);
        }
        return rest_ensure_response(self::parse($payload, $this->settings->string('pagespeed_strategy')));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public static function parse(array $payload, string $strategy): array
    {
        $lighthouse = is_array($payload['lighthouseResult'] ?? null) ? $payload['lighthouseResult'] : [];
        $audits = is_array($lighthouse['audits'] ?? null) ? $lighthouse['audits'] : [];
        $metric = static fn(string $key): mixed => $audits[$key]['numericValue'] ?? null;
        $opportunities = [];
        foreach ($audits as $id => $audit) {
            $savings = is_array($audit) ? (float) ($audit['details']['overallSavingsMs'] ?? 0) : 0.0;
            if (!is_array($audit) || ($audit['details']['type'] ?? '') !== 'opportunity' || $savings <= 0) {
                continue;
            }
            $opportunities[] = ['id' => (string) $id, 'title' => (string) ($audit['title'] ?? $id), 'savings_ms' => (int) round($savings)];
        }
        usort($opportunities, static fn(array $left, array $right): int => $right['savings_ms'] <=> $left['savings_ms']);
        return [
            'provider' => 'Google PageSpeed Insights v5 / Lighthouse',
            'strategy' => $strategy === 'desktop' ? 'desktop' : 'mobile',
            'performance_score' => (int) round(100 * (float) ($lighthouse['categories']['performance']['score'] ?? 0)),
            'metrics' => [
                'fcp_ms' => $metric('first-contentful-paint'),
                'lcp_ms' => $metric('largest-contentful-paint'),
                'speed_index_ms' => $metric('speed-index'),
                'tbt_ms' => $metric('total-blocking-time'),
                'cls' => $metric('cumulative-layout-shift'),
            ],
            'opportunities' => array_slice($opportunities, 0, 10),
            'fetched_at' => (string) ($lighthouse['fetchTime'] ?? ''),
        ];
    }
}
