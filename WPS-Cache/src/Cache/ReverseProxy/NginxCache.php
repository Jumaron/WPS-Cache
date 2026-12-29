<?php

declare(strict_types=1);

namespace WPSCache\Cache\ReverseProxy;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

final readonly class NginxCache implements Module, Purgeable
{
    private string $endpoint;

    public function __construct(Settings $settings)
    {
        $this->endpoint = sprintf(
            'http://%s:%d%s?path=',
            $settings->string('nginx_host'),
            $settings->integer('nginx_port'),
            $settings->string('nginx_purge_path'),
        );
    }

    public function id(): string
    {
        return 'nginx';
    }

    public function boot(): void
    {
        add_action('wpsc_cache_url_cleared', [$this, 'purgeUrl'], 10, 1);
    }

    public function purge(): void
    {
        $this->request('/*');
    }

    public function purgeUrl(string $url): void
    {
        $path = parse_url($url, PHP_URL_PATH);
        if ($path !== false) {
            $this->request($path ?? '/');
        }
    }

    private function request(string $path): void
    {
        $response = wp_remote_request($this->endpoint . rawurlencode($path), [
            'method' => 'PURGE',
            'timeout' => 3,
            'blocking' => false,
            'redirection' => 0,
        ]);
        if (is_wp_error($response)) {
            error_log('[WPS-Cache] Nginx purge failed: ' . $response->get_error_message());
        }
    }
}
