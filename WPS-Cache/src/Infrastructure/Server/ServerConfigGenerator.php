<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Server;

use WPSCache\Config\Settings;

/** Copyable server recipes. Never edits server-owned files. */
final class ServerConfigGenerator
{
    public function nginx(Settings $settings): string
    {
        $ttl = $settings->cacheLifetime();
        $cookies = $this->mapRules($settings->bypassCookies(true));
        $paths = $this->mapRules([
            '?', '/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wc-api/',
            '/cart', '/checkout', '/my-account', ...$settings->strings('excluded_urls'),
        ]);
        $agents = $this->mapRules($settings->strings('cache_bypass_user_agents'));
        return <<<NGINX
# WPS Cache – review each section with your host, then run nginx -t.
# 1. In http {}. Use a unique zone and directory for this site.
fastcgi_cache_path /var/cache/nginx/wps levels=1:2 keys_zone=WPSC:100m inactive={$ttl}s max_size=1g;
map \$request_method \$wpsc_skip_method { default 1; GET 0; }
map "\$http_authorization\$http_x_wp_nonce\$http_range\$http_cache_control\$http_pragma" \$wpsc_skip_headers {
    default 1;
    "" 0;
}
map \$http_cookie \$wpsc_skip_cookie {
    default 0;
{$cookies}}
map \$request_uri \$wpsc_skip_uri {
    default 0;
{$paths}}
map \$http_user_agent \$wpsc_skip_agent {
    default 0;
{$agents}}
# Store only complete public pages approved by the WPS Cache writer or reader.
map "\$upstream_status:\$upstream_http_x_wps_cache" \$wpsc_skip_response {
    default 1;
    "200:MISS" 0;
    "200:HIT" 0;
}

# 2. In the existing PHP location for this site's WordPress front controller.
# Preserve origin Cache-Control, Set-Cookie and Vary. Never ignore these headers.
fastcgi_cache WPSC;
fastcgi_cache_key "\$scheme://\$http_host\$request_uri";
fastcgi_cache_lock on;
fastcgi_cache_bypass \$wpsc_skip_method \$wpsc_skip_headers \$wpsc_skip_cookie \$wpsc_skip_uri \$wpsc_skip_agent;
fastcgi_no_cache \$wpsc_skip_method \$wpsc_skip_headers \$wpsc_skip_cookie \$wpsc_skip_uri \$wpsc_skip_agent \$wpsc_skip_response;
# Optional diagnostics after checking add_header inheritance:
# add_header X-WPS-FastCGI-Cache \$upstream_cache_status always;
# A protected PURGE receiver supporting ?path= requires separate host setup.
# Flush this zone whenever bypass rules, device mode or page caching change.

# 3. In server {}, merge with existing public static-file locations.
# Keep private uploads out of this location. Only content-hashed files merit expires 1y.
location ~* \.(?:css|js|jpg|jpeg|png|gif|svg|webp|avif|woff2?|ttf|otf)$ {
    expires 1d;
    try_files \$uri =404;
}
NGINX;
    }

    /** @param list<string> $fragments */
    private function mapRules(array $fragments): string
    {
        $rules = '';
        foreach (array_unique($fragments) as $fragment) {
            if ($fragment === '') {
                continue;
            }
            // Escape literals for both nginx's config parser and PCRE. Each
            // fragment gets its own map entry to avoid one huge regex token.
            $literal = preg_replace_callback('/[^a-zA-Z0-9_\/.-]/', static fn(array $m): string =>
                sprintf('\\x%02X', ord($m[0])), $fragment);
            $rules .= '    "~*' . str_replace(['.', '-'], ['\.', '\-'], (string) $literal) . '" 1;' . "\n";
        }
        return $rules;
    }

    public function apacheStaticAssets(): string
    {
        return <<<'APACHE'
# Optional. Apply only to a public static-asset directory.
# Reserve year-long immutable caching for content-hashed filenames.
<IfModule mod_expires.c>
  <FilesMatch "(?i)\.(css|js|jpe?g|png|gif|svg|webp|avif|woff2?|ttf|otf)$">
    ExpiresActive On
    ExpiresDefault "access plus 1 day"
  </FilesMatch>
</IfModule>
APACHE;
    }
}
