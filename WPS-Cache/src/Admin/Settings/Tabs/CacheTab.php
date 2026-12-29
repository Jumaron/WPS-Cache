<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

final readonly class CacheTab implements SettingsTab
{
    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();

        $renderer->renderCard(
            "Page Caching",
            "Serve static HTML copies of your pages.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "html_cache",
                    "Enable page cache",
                    "Serve prebuilt HTML to eligible visitors for dramatically faster responses.",
                );
                $renderer->renderConditionalGroup(['html_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput(
                        "cache_lifetime",
                        "Cache lifespan",
                        "Seconds before a cached page expires. 3,600 seconds is a solid default.",
                        "number",
                        ["min" => "60", "max" => "31536000"],
                    );
                    $renderer->renderRadioGroup(
                        "preload_interval",
                        "Automatic preload",
                        "Choose how often WPS Cache should rebuild the warm cache.",
                        [
                            "hourly" => "Hourly",
                            "daily" => "Daily",
                            "weekly" => "Weekly",
                            "disabled" => "Off",
                        ],
                    );
                    $renderer->renderTextarea(
                        "excluded_urls",
                        "Never cache these URLs",
                        "Add one path per line. Useful for accounts, carts, and personalized pages.",
                        ["placeholder" => "/my-account/\n/contact/"],
                    );
                }, 'all', 'Page cache settings');
            },
            "dashicons-html",
        );

        $renderer->renderCard(
            "Object Cache (Redis)",
            "Cache database queries and dynamic data.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "redis_cache",
                    "Enable Redis object cache",
                    "Store repeated database results in a reachable Redis service.",
                );
                $renderer->renderConditionalGroup(['redis_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("redis_host", "Host", "Usually 127.0.0.1 or the private service hostname.");
                    $renderer->renderInput("redis_port", "Port", "Redis commonly listens on 6379.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("redis_db", "Database", "Logical Redis database from 0 to 15.", "number", ["min" => "0", "max" => "15"]);
                    $renderer->renderInput("redis_password", "Password", "Optional. Leave blank to keep the saved password.", "password");
                    $renderer->renderInput("redis_prefix", "Key prefix", "Separates this site's keys from other applications.");
                    $renderer->renderToggle("redis_tls", "Use TLS", "Encrypt the connection with the tls:// transport.");
                }, 'all', 'Redis connection settings');
            },
            "dashicons-database",
        );

        $renderer->renderCard(
            "Object Cache (Memcached)",
            "Selectable persistent object caching with namespace-safe invalidation. Enabling it disables Redis because WordPress supports one object-cache drop-in.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "memcached_cache",
                    "Enable Memcached object cache",
                    "Requires the PHP Memcached extension and a reachable daemon.",
                );
                $renderer->renderConditionalGroup(['memcached_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("memcached_host", "Host", "Usually 127.0.0.1 or the private service hostname.");
                    $renderer->renderInput("memcached_port", "Port", "Memcached commonly listens on 11211.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("memcached_prefix", "Key prefix", "Separates this site's keys from other applications.");
                    $renderer->renderInput("memcached_persistent_id", "Persistent connection ID", "Reuses the PHP connection between requests.");
                }, 'all', 'Memcached connection settings');
            },
            "dashicons-database-view",
        );

        $renderer->renderCard(
            "Server Integration (Nginx FastCGI)",
            "Purge a host-managed FastCGI cache. Copy the generated server recipe from Delivery Rules.",
            static function () use ($renderer): void {
                $renderer->renderToggle("nginx_cache", "Enable Nginx purge", "Sends non-blocking PURGE requests to the configured local endpoint.");
                $renderer->renderConditionalGroup(['nginx_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("nginx_host", "Nginx host", "Local address that accepts purge requests.");
                    $renderer->renderInput("nginx_port", "Nginx port", "The internal listener port.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("nginx_purge_path", "Purge endpoint", "Path configured by the Nginx cache recipe.");
                }, 'all', 'Nginx purge settings');
            },
            "dashicons-admin-site-alt3",
        );

        $renderer->renderCard(
            "Server Integration (Varnish)",
            "Send Purge requests to Varnish.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "varnish_cache",
                    "Enable Varnish purge",
                    "Clear Varnish automatically when WordPress content changes.",
                );
                $renderer->renderConditionalGroup(['varnish_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("varnish_host", "Varnish host", "Local address that accepts purge requests.");
                    $renderer->renderInput("varnish_port", "Varnish port", "Varnish commonly listens on 6081.", "number", ["min" => "1", "max" => "65535"]);
                }, 'all', 'Varnish connection settings');
            },
            "dashicons-cloud",
        );

        $renderer->renderCard(
            "Smart Navigation",
            "Preload pages before click.",
            static function () use ($renderer): void {
                $renderer->renderToggle(
                    "speculative_loading",
                    "Enable Instant Click",
                    "Automatically uses Prerender (Modern) or Prefetch (Legacy).",
                );
            },
            "dashicons-controls-forward",
        );

        $renderer->formEnd();
    }
}
