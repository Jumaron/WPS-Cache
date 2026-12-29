<?php

declare(strict_types=1);

namespace WPSCache\Scheduling;

use WPSCache\Config\Settings;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Keep cron, AJAX and CLI cache variants in sync with DeviceClassifier. */
final readonly class PreloadClient
{
    /** @var array<string, string> */
    private array $agents;

    public function __construct(Settings $settings, private SameOriginUrlGuard $guard)
    {
        $mode = $settings->string('cache_device_mode');
        $name = 'WPS-Cache-Preloader/' . WPSC_VERSION;
        $agents = ['desktop' => $name];
        if ($mode !== 'shared') {
            $agents['mobile'] = 'Mozilla/5.0 (iPhone) Mobile ' . $name;
        }
        if ($mode === 'tablet') {
            $agents['tablet'] = 'Mozilla/5.0 (iPad) ' . $name;
        }
        $this->agents = $agents;
    }

    /** @return array<string, int> HTTP status per attempted variant. Zero indicates a transport failure. */
    public function warm(string $url, int $timeout = 5): array
    {
        if (!$this->guard->allows($url)) {
            return [];
        }

        $options = [
            'timeout' => $timeout,
            'redirection' => 0,
            'cookies' => [],
            'sslverify' => apply_filters('https_local_ssl_verify', true),
        ];
        $codes = [];
        foreach ($this->agents as $variant => $agent) {
            $response = wp_safe_remote_get($url, $options + ['headers' => ['User-Agent' => $agent]]);
            $codes[$variant] = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        }
        return $codes;
    }
}
