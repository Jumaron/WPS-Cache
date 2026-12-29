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
        $renderer->renderCard('Cache identity', 'Control exactly which requests share a page-cache entry.', static function () use ($renderer): void {
            $renderer->renderRadioGroup('cache_device_mode', 'Device variants', 'Shared, mobile/desktop, or tablet/mobile/desktop cache keys.', ['shared' => 'Shared', 'mobile' => 'Mobile + desktop', 'tablet' => 'Tablet + mobile + desktop']);
            $renderer->renderRadioGroup('cache_query_mode', 'Query strings', 'Ignore all parameters, create canonical variants, or accept only an allowlist.', ['variants' => 'Canonical variants', 'allowlist' => 'Allowlist only', 'ignore' => 'Ignore all']);
            $renderer->renderConditionalGroup(['cache_query_mode' => ['variants']], static function () use ($renderer): void {
                $renderer->renderTextarea('cache_ignored_query_params', 'Ignored tracking parameters', 'Wildcards are supported. These parameters never create additional cache files.', ['placeholder' => "utm_*\nfbclid\ngclid"]);
            }, 'all', 'Canonical query settings');
            $renderer->renderConditionalGroup(['cache_query_mode' => ['allowlist']], static function () use ($renderer): void {
                $renderer->renderTextarea('cache_query_allowlist', 'Allowed query parameters', 'Only these parameters may create public cache variants.', ['placeholder' => "page\nlang"]);
            }, 'all', 'Query allowlist settings');
            $renderer->renderTextarea('cache_query_denylist', 'Denied query parameters', 'Any matching request bypasses cache.');
        }, 'dashicons-randomize');

        $renderer->renderCard('Request safety', 'Keep personalized and incompatible requests out of public cache.', static function () use ($renderer): void {
            $renderer->renderTextarea('cache_bypass_cookies', 'Custom bypass cookies', 'Cookie-name fragments, one per line.');
            $renderer->renderTextarea('cache_bypass_user_agents', 'User-agent exclusions', 'Literal user-agent fragments, one per line.');
            $renderer->renderTextarea('cache_logged_in_roles', 'Cache logged-in roles', 'Advanced: per-user variants require WPSC_PRIVATE_CACHE_DIR pointing outside the public web root.', ['placeholder' => "subscriber\ncustomer"]);
            $renderer->renderToggle('cache_feeds', 'Cache feeds', 'Allow eligible RSS/Atom HTML/XML responses through runtime caching.');
            $renderer->renderToggle('cache_search', 'Cache searches', 'Allow canonical search result cache variants.');
        }, 'dashicons-shield');

        $renderer->renderCard('Revalidation and preload', 'Prevent stampedes and warm the complete sitemap in resumable batches.', static function () use ($renderer): void {
            $renderer->renderInput('cache_stale_ttl', 'Serve stale window (seconds)', 'Other requests may receive stale content while one request rebuilds.', 'number', ['min' => 0, 'max' => 86400]);
            $renderer->renderInput('cache_regeneration_lock', 'Regeneration lock (seconds)', 'Automatic dead-lock expiry.', 'number', ['min' => 1, 'max' => 300]);
            $renderer->renderRadioGroup('preload_source', 'URL discovery', 'WordPress core sitemaps are followed recursively with a database fallback.', ['sitemap' => 'Sitemap', 'both' => 'Sitemap + database', 'wordpress' => 'Database only']);
            $renderer->renderInput('preload_batch_size', 'Scheduled batch size', 'Each cron worker processes this many URLs.', 'number', ['min' => 1, 'max' => 500]);
            $renderer->renderInput('preload_concurrency', 'Manual concurrency', 'Parallel browser-admin warmup requests.', 'number', ['min' => 1, 'max' => 10]);
        }, 'dashicons-update');

        $renderer->renderCard('REST API cache', 'Cache successful anonymous GET responses for public routes.', static function () use ($renderer): void {
            $renderer->renderToggle('rest_cache', 'Enable REST response cache', 'Mutation and authenticated requests always bypass.');
            $renderer->renderConditionalGroup(['rest_cache' => ['1']], static function () use ($renderer): void {
                $renderer->renderInput('rest_cache_ttl', 'Response lifespan', 'Seconds to retain public REST responses, independent of page cache.', 'number', ['min' => 10, 'max' => 86400]);
                $renderer->renderTextarea('rest_cache_routes', 'Route allowlist', 'Route patterns such as /wp/v2/posts/*. Leave empty to cache eligible public routes except users.');
            }, 'all', 'REST cache settings');
            $renderer->renderToggle('fragment_hole_punch', 'Dynamic fragment hole punching', 'Signed no-store REST fragments update personalized regions inside otherwise static pages.');
        }, 'dashicons-rest-api');
        $renderer->formEnd();

        $renderer->renderCard('Targeted purge', 'Invalidate one URL locally and at configured reverse proxies/CDNs.', static function (): void {
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="wpsc-inline-tool">
                <?php wp_nonce_field('wpsc_purge_url'); ?>
                <input type="hidden" name="action" value="wpsc_purge_url">
                <label class="screen-reader-text" for="wpsc-purge-url">URL</label>
                <input class="wpsc-input" id="wpsc-purge-url" type="url" name="url" required value="<?php echo esc_attr(home_url('/')); ?>">
                <button class="wpsc-btn-primary" type="submit">Purge URL</button>
            </form>
            <?php
        }, 'dashicons-trash');

        $renderer->renderCard('Server recipes', 'Copyable configuration is generated but never written to server-owned files.', function () use ($renderer): void {
            $this->codeBox('wpsc-nginx-config', 'Nginx FastCGI cache + static assets', $this->serverConfig->nginx($renderer->settings));
            $this->codeBox('wpsc-apache-assets', 'Apache static-asset browser cache', $this->serverConfig->apacheStaticAssets());
        }, 'dashicons-editor-code');
    }

    private function codeBox(string $id, string $label, string $content): void
    {
        echo '<label class="wpsc-setting-label" for="' . esc_attr($id) . '">' . esc_html($label) . '</label><div class="wpsc-code-wrap"><textarea readonly id="' . esc_attr($id) . '" class="wpsc-textarea wpsc-code-box" rows="12">' . esc_textarea($content) . '</textarea><button type="button" class="wpsc-btn-secondary wpsc-copy-trigger" data-copy-target="' . esc_attr($id) . '">Copy</button></div>';
    }
}
