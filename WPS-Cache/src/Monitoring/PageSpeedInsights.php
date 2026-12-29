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
        $endpoint = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . http_build_query([
            'url' => home_url('/'),
            'strategy' => $this->settings->string('pagespeed_strategy') === 'desktop' ? 'desktop' : 'mobile',
            'category' => 'performance',
            'prettyPrint' => 'false',
        ], '', '&', PHP_QUERY_RFC3986);
        $response = wp_safe_remote_get($endpoint, [
            'timeout' => 120, 'redirection' => 0,
            'headers' => ['Accept' => 'application/json', 'X-Goog-Api-Key' => $this->settings->string('pagespeed_api_key')],
        ]);
        if (is_wp_error($response)) {
            return new \WP_Error('pagespeed_failed', 'Could not reach PageSpeed Insights.', ['status' => 502]);
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            return new \WP_Error('pagespeed_failed', "PageSpeed Insights returned HTTP {$status}. Check the saved API key and quota.", ['status' => 502]);
        }
        $payload = json_decode(wp_remote_retrieve_body($response), true);
        $report = $payload['lighthouseResult'] ?? null;
        if (!is_array($report) || $report === [] || ($report['runtimeError']['code'] ?? 'NO_ERROR') !== 'NO_ERROR') {
            return new \WP_Error('pagespeed_failed', 'Lighthouse could not complete the test. Check that the homepage is publicly reachable.', ['status' => 502]);
        }
        return rest_ensure_response(self::parse($payload, $this->settings->string('pagespeed_strategy')));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public static function parse(array $payload, string $strategy): array
    {
        $lighthouse = is_array($payload['lighthouseResult'] ?? null) ? $payload['lighthouseResult'] : [];
        $audits = is_array($lighthouse['audits'] ?? null) ? $lighthouse['audits'] : [];
        $score = $lighthouse['categories']['performance']['score'] ?? null;
        $metric = static function (string $key) use ($audits): int|float|null {
            $value = $audits[$key]['numericValue'] ?? null;
            return is_numeric($value) && is_finite((float) $value) ? $value + 0 : null;
        };
        $opportunities = [];
        foreach ($audits as $id => $audit) {
            if (!is_array($audit)) {
                continue;
            }
            // Lighthouse insights report overlapping savings by metric. Never add them together.
            $times = ($audit['details']['type'] ?? '') === 'opportunity'
                ? [$audit['details']['overallSavingsMs'] ?? 0]
                : [$audit['metricSavings']['LCP'] ?? 0, $audit['metricSavings']['FCP'] ?? 0, $audit['metricSavings']['TBT'] ?? 0];
            $savings = 0;
            foreach ($times as $time) {
                if (is_numeric($time)) {
                    $savings = max($savings, (int) round((float) $time));
                }
            }
            if ($savings > 0) {
                $opportunities[] = ['id' => (string) $id, 'title' => is_string($audit['title'] ?? null) ? $audit['title'] : (string) $id, 'savings_ms' => $savings];
            }
        }
        usort($opportunities, static fn(array $left, array $right): int => $right['savings_ms'] <=> $left['savings_ms']);
        return [
            'provider' => 'Google PageSpeed Insights v5 / Lighthouse',
            'strategy' => $strategy === 'desktop' ? 'desktop' : 'mobile',
            'performance_score' => is_numeric($score) && $score >= 0 && $score <= 1 ? (int) round(100 * (float) $score) : null,
            'metrics' => [
                'fcp_ms' => $metric('first-contentful-paint'),
                'lcp_ms' => $metric('largest-contentful-paint'),
                'speed_index_ms' => $metric('speed-index'),
                'tbt_ms' => $metric('total-blocking-time'),
                'cls' => $metric('cumulative-layout-shift'),
            ],
            'opportunities' => array_slice($opportunities, 0, 10),
            'fetched_at' => is_string($lighthouse['fetchTime'] ?? null) ? $lighthouse['fetchTime'] : '',
        ];
    }
}
