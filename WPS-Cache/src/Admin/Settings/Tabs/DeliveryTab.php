<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;
use WPSCache\Infrastructure\Server\ServerConfigGenerator;

final readonly class DeliveryTab implements SettingsTab
{
    public function __construct(
        private ServerConfigGenerator $serverConfig,
    ) {
    }

    public function render(SettingsRenderer $renderer): void
    {
        $renderer->formStart();
        $renderer->renderCard('Page variants', 'Choose when two requests can share the same cached page.', static function () use ($renderer): void {
            $renderer->renderRadioGroup('cache_device_mode', 'Device variants', 'Use Shared for responsive sites that send identical HTML to every device. Split copies only if your theme sends different markup.', ['shared' => 'Shared', 'mobile' => 'Mobile + desktop', 'tablet' => 'Tablet + mobile + desktop']);
            $renderer->renderRadioGroup('cache_query_mode', 'Query strings', 'Only ignore parameters if they never change your content. WordPress routing and sensitive parameters still bypass that rule.', ['variants' => 'Separate variants', 'allowlist' => 'Allowlist only', 'ignore' => 'Ignore parameters']);
            $renderer->renderConditionalGroup(['cache_query_mode' => ['variants']], static function () use ($renderer): void {
                $renderer->renderTextarea('cache_ignored_query_params', 'Ignored tracking parameters', 'Enter one name per line. Use * as a wildcard. These parameters do not create extra copies.', ['placeholder' => "utm_*\nfbclid\ngclid"]);
            }, 'all', 'Canonical query settings');
            $renderer->renderConditionalGroup(['cache_query_mode' => ['allowlist']], static function () use ($renderer): void {
                $renderer->renderTextarea('cache_query_allowlist', 'Allowed query parameters', 'Enter one name per line. Other parameters bypass the cache unless ignored.', ['placeholder' => "page\nlang"]);
            }, 'all', 'Query allowlist settings');
            $renderer->renderTextarea('cache_query_denylist', 'Query parameters to bypass', 'Enter one name per line. Requests with any of these parameters skip the cache.');
        }, 'delivery');

        $renderer->renderCard('Cache exclusions and exceptions', 'Control how WPS Cache handles personalized pages, feeds and searches.', static function () use ($renderer): void {
            $renderer->renderTextarea('cache_bypass_cookies', 'Cookies to bypass', 'Skip caching when a cookie name contains one of these fragments. Enter one per line.');
            $renderer->renderTextarea('cache_bypass_user_agents', 'User-agent exclusions', 'Enter one exact fragment per line to exclude matching browsers or bots.');
            $renderer->renderTextarea('cache_logged_in_roles', 'Private template cache', 'Optional. Enter one role per line to reuse published post templates for up to five minutes within the same login session. Requires WPSC_PRIVATE_CACHE_DIR outside the web root. Exclude pages with live or sensitive content.', ['placeholder' => 'subscriber']);
            $renderer->renderToggle('cache_feeds', 'Cache feeds', 'Store eligible RSS and Atom feeds in the page cache.');
            $renderer->renderToggle('cache_search', 'Cache search results', 'Store a separate page for each eligible search query.');
        }, 'tweaks');

        $renderer->renderCard('Expired pages', 'Choose what visitors see while WordPress builds a fresh copy.', static function () use ($renderer): void {
            $renderer->renderInput('cache_stale_ttl', 'Grace period (seconds)', 'Allow visitors to see an expired copy while WordPress builds a new one.', 'number', ['min' => 0, 'max' => 86400]);
            $renderer->renderInput('cache_regeneration_lock', 'Regeneration lock (seconds)', 'Set how long to wait before another request can retry a stalled refresh.', 'number', ['min' => 1, 'max' => 300]);
        }, 'refresh');

        $renderer->renderCard('REST API cache', 'Save successful responses to public GET requests from signed-out visitors.', static function () use ($renderer): void {
            $renderer->renderToggle('rest_cache', 'Enable REST response cache', 'Signed-in requests and requests that change data always bypass the cache.');
            $renderer->renderConditionalGroup(['rest_cache' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('rest_cache_ttl', 'Response lifespan (seconds)', 'This expiry applies only to REST responses.', 'number', ['min' => 10, 'max' => 86400]);
                $renderer->renderTextarea('rest_cache_routes', 'Route allowlist', 'Leave blank for public posts, pages, media, categories and tags. Enter one pattern per line, such as /wp/v2/posts/*. Custom routes must also send Cache-Control: public.');
            }, 'all', 'REST cache settings');
            $renderer->renderToggle('fragment_hole_punch', 'Dynamic page fragments', 'Refresh public sections of cached pages with signed, uncached REST requests. Never include private data.');
        }, 'css_js');
        $renderer->renderCard(
            "Nginx FastCGI cache",
            "Copy the Nginx configuration from Cache delivery to set up purging on your server.",
            static function () use ($renderer): void {
                $renderer->renderToggle("nginx_cache", "Enable Nginx purge", "Send PURGE requests to your local server without waiting for a response.");
                $renderer->renderConditionalGroup(['nginx_cache' => ['1']], static function () use ($renderer): void {
                    $renderer->renderInput("nginx_host", "Nginx host", "Local address that accepts purge requests.");
                    $renderer->renderInput("nginx_port", "Nginx port", "Enter the port that accepts purge requests.", "number", ["min" => "1", "max" => "65535"]);
                    $renderer->renderInput("nginx_purge_path", "Purge endpoint", "Use the path in your Nginx configuration.");
                }, 'all', 'Nginx purge settings');
            },
            "delivery",
        );

        $renderer->renderCard(
            "Varnish cache",
            "Connect to a Varnish server that accepts PURGE requests.",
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
            "cdn",
        );

        $renderer->formEnd();

        $renderer->renderCard('Purge a single URL', 'Clear a URL on this site from the local cache and connected proxies and CDNs.', static function (): void {
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="wpsc-inline-tool">
                <?php SettingsRenderer::actionNonce('wpsc_purge_url'); ?>
                <input type="hidden" name="action" value="wpsc_purge_url">
                <label class="screen-reader-text" for="wpsc-purge-url">URL</label>
                <input class="wpsc-input" id="wpsc-purge-url" type="url" name="url" required value="<?php echo esc_attr(home_url('/')); ?>">
                <button class="wpsc-btn-primary" type="submit">Purge URL</button>
            </form>
            <?php
        }, 'trash');

        $renderer->renderCard('Server configuration', 'Copy these rules into your server configuration. WPS Cache does not change server files.', function () use ($renderer): void {
            $this->codeBox('wpsc-nginx-config', 'Nginx FastCGI cache + static assets', $this->serverConfig->nginx($renderer->settings));
            $this->codeBox('wpsc-apache-assets', 'Apache static-asset browser cache', $this->serverConfig->apacheStaticAssets());
        }, 'css_js');
    }

    private function codeBox(string $id, string $label, string $content): void
    {
        echo '<label class="wpsc-setting-label" for="' . esc_attr($id) . '">' . esc_html($label) . '</label><div class="wpsc-code-wrap"><textarea readonly id="' . esc_attr($id) . '" class="wpsc-textarea wpsc-code-box" rows="12">' . esc_textarea($content) . '</textarea><button type="button" class="wpsc-btn-secondary wpsc-copy-trigger" data-copy-target="' . esc_attr($id) . '">Copy</button></div>';
    }
}
