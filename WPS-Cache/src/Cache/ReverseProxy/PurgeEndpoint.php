<?php

declare(strict_types=1);

namespace WPSCache\Cache\ReverseProxy;

use WPSCache\Infrastructure\Http\SameOriginUrlGuard;

/** Shared transport for administrator-configured, often private HTTP proxies. */
final readonly class PurgeEndpoint
{
    private ?string $origin;

    public function __construct(string $host, int $port)
    {
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = '[' . $address . ']';
        } elseif (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            $this->origin = null;
            return;
        }
        $this->origin = $port >= 1 && $port <= 65535 ? "http://$host:$port" : null;
    }

    /** Targeted purges must never be interpreted as a full wildcard purge. */
    public static function sitePath(string $url): ?string
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $url = home_url($url);
        }
        if (!(new SameOriginUrlGuard(home_url('/')))->allows($url)) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH) ?? '/';
        return is_string($path) && !preg_match('~[\x00-\x1f\x7f*\\\\]|/\.\.?(?:/|$)|^//~', rawurldecode($path)) ? $path : null;
    }

    /** @param array<string, string> $headers */
    public function send(string $target, array $headers = []): void
    {
        if ($this->origin === null) {
            return;
        }
        $site = parse_url(home_url('/'));
        $headers['Host'] = ($site['host'] ?? 'localhost') . (isset($site['port']) ? ':' . $site['port'] : '');
        $headers['User-Agent'] = 'WPS-Cache-Purger/1.0';
        $response = wp_remote_request($this->origin . $target, [
            'method' => 'PURGE',
            'headers' => $headers,
            'blocking' => false,
            'redirection' => 0,
            'timeout' => 1,
        ]);
        if (is_wp_error($response)) {
            error_log('[WPS-Cache] Could not dispatch a reverse proxy purge request.');
        }
    }
}
