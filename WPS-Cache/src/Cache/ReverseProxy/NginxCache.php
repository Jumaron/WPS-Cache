<?php

declare(strict_types=1);

namespace WPSCache\Cache\ReverseProxy;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;

final readonly class NginxCache implements Module, Purgeable
{
    private PurgeEndpoint $endpoint;
    private string $path;

    public function __construct(Settings $settings)
    {
        $this->endpoint = new PurgeEndpoint($settings->string('nginx_host'), $settings->integer('nginx_port'));
        $this->path = $settings->string('nginx_purge_path');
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
        $path = PurgeEndpoint::sitePath($url);
        if ($path !== null) {
            $this->request($path);
        }
    }

    private function request(string $path): void
    {
        if (preg_match('~^/(?!/)[a-zA-Z0-9/_-]*$~D', $this->path)) {
            $this->endpoint->send($this->path . '?path=' . rawurlencode($path));
        }
    }
}
