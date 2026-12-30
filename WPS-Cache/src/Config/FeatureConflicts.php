<?php

declare(strict_types=1);

namespace WPSCache\Config;

use WPSCache\Infrastructure\WordPress\DropInManager;

/** Only claim operations that compete for a file, rewrite the same output or schedule the same work. */
final class FeatureConflicts
{
    /** Setting prefixes end with *. Explicit groups keep unrelated tools available. */
    private const array FIELDS = [
        'page caching' => ['html_cache', 'cache_*', 'excluded_urls', 'preload_*', 'fragment_hole_punch'],
        'REST caching' => ['rest_cache*'],
        'CSS minification' => ['css_minify'],
        'CSS combination' => ['css_combine'],
        'asynchronous CSS' => ['css_async', 'css_critical_rendered'],
        'unused CSS removal' => ['remove_unused_css', 'css_safelist', 'css_linked_prune'],
        'JavaScript minification' => ['js_minify'],
        'JavaScript combination' => ['js_combine'],
        'script scheduling' => ['js_defer', 'js_defer_inline', 'js_delay*', 'excluded_js_execution'],
        'HTML minification' => ['html_minify'],
        'CDN rewriting' => ['cdn_*'],
        'Cloudflare caching' => ['cf_*'],
        'Nginx purging' => ['nginx_*'],
        'Varnish purging' => ['varnish_*'],
        'image processing' => ['image_optimize_upload', 'image_background_*', 'image_quality', 'image_lossless',
            'image_backup_originals', 'image_preserve_original_file', 'image_max_width', 'image_max_height',
            'image_preserve_exif', 'image_smart_crop', 'image_optimize_sizes', 'image_exclusions', 'image_custom_folders',
            'image_watermark_id'],
        'image conversion' => ['image_generate_webp', 'image_generate_avif', 'image_adaptive_*'],
        'WebP conversion' => ['image_generate_webp'],
        'AVIF conversion' => ['image_generate_avif'],
        'image lazy loading' => ['media_lazy_load', 'media_lazy_load_exclude_count'],
        'iframe lazy loading' => ['media_lazy_load_iframes'],
        'background lazy loading' => ['media_lazy_backgrounds'],
        'image placeholders' => ['media_lqip'],
        'image sizing' => ['media_add_dimensions'],
        'main image preloading' => ['media_lcp_preload'],
        'local avatar caching' => ['gravatar_local_cache'],
        'delayed rendering' => ['lazy_render_selectors'],
        'media offload' => ['media_offload_*'],
        'Google Fonts' => ['font_localize_google', 'font_auto_preload_localized', 'font_subset_text'],
        'font display changes' => ['font_display_swap'],
        'asset unloading' => ['asset_unload_rules', 'woo_unload_assets'],
        'speculative loading' => ['speculative_loading'],
        'Heartbeat' => ['heartbeat_*'],
        'frontend Heartbeat control' => ['heartbeat_disable_frontend', 'heartbeat_frequency'],
        'admin Heartbeat control' => ['heartbeat_disable_admin', 'heartbeat_disable_dashboard', 'heartbeat_frequency'],
        'editor Heartbeat control' => ['heartbeat_disable_admin', 'heartbeat_disable_editor', 'heartbeat_frequency'],
        'jQuery Migrate removal' => ['bloat_remove_jquery_migrate'],
        'emoji removal' => ['bloat_disable_emojis'],
        'query string removal' => ['bloat_remove_query_strings'],
        'XML-RPC' => ['bloat_disable_xmlrpc'],
        'feed disabling' => ['bloat_disable_rss', 'cache_feeds'],
        'embed removal' => ['bloat_disable_embeds'],
        'scheduled database cleanup' => ['db_schedule'],
    ];

    /** Dedicated providers. Multi-purpose plugins are checked below by enabled module. */
    private const PROVIDERS = [
        'wp-super-cache/wp-cache.php' => ['WP Super Cache', 'page caching'],
        'cache-enabler/cache-enabler.php' => ['Cache Enabler', 'page caching'],
        'wp-rest-cache/wp-rest-cache.php' => ['WP REST Cache', 'REST caching'],
        'cdn-enabler/cdn-enabler.php' => ['CDN Enabler', 'CDN rewriting'],
        'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php' => ['Super Page Cache', 'Cloudflare caching'],
        'nginx-helper/nginx-helper.php' => ['Nginx Helper', 'Nginx purging'],
        'varnish-http-purge/varnish-http-purge.php' => ['Proxy Cache Purge', 'Varnish purging'],
        'ewww-image-optimizer/ewww-image-optimizer.php' => ['EWWW Image Optimizer', 'image processing', 'image conversion'],
        'wp-smushit/wp-smush.php' => ['Smush', 'image processing', 'image conversion'],
        'shortpixel-image-optimiser/wp-shortpixel.php' => ['ShortPixel', 'image processing', 'image conversion'],
        'imagify/imagify.php' => ['Imagify', 'image processing', 'image conversion'],
        'webp-express/webp-express.php' => ['WebP Express', 'WebP conversion'],
        'webp-converter-for-media/webp-converter-for-media.php' => ['Converter for Media', 'image conversion'],
        'amazon-s3-and-cloudfront/wordpress-s3.php' => ['WP Offload Media', 'media offload'],
        'amazon-s3-and-cloudfront-pro/wordpress-s3-pro.php' => ['WP Offload Media Pro', 'media offload'],
        'rocket-lazy-load/rocket-lazy-load.php' => ['LazyLoad by WP Rocket', 'image lazy loading', 'iframe lazy loading'],
        'a3-lazy-load/a3-lazy-load.php' => ['a3 Lazy Load', 'image lazy loading', 'iframe lazy loading'],
        'host-webfonts-local/host-webfonts-local.php' => ['OMGF', 'Google Fonts'],
        'wp-asset-clean-up/wpacu.php' => ['Asset CleanUp', 'asset unloading'],
        'async-javascript/async-javascript.php' => ['Async JavaScript', 'script scheduling'],
        'speculation-rules/load.php' => ['Speculative Loading', 'speculative loading'],
        'heartbeat-control/heartbeat-control.php' => ['Heartbeat Control', 'Heartbeat'],
        'disable-emojis/disable-emojis.php' => ['Disable Emojis', 'emoji removal'],
        'disable-xml-rpc/disable-xml-rpc.php' => ['Disable XML-RPC', 'XML-RPC'],
        'disable-feeds/disable-feeds.php' => ['Disable Feeds', 'feed disabling'],
        'disable-embeds/disable-embeds.php' => ['Disable Embeds', 'embed removal'],
    ];

    private const array LITESPEED_GUEST = [
        'optm-css_min' => 'CSS minification', 'optm-css_comb' => 'CSS combination',
        'optm-css_async' => 'asynchronous CSS', 'optm-js_min' => 'JavaScript minification',
        'optm-js_comb' => 'JavaScript combination', 'optm-js_defer' => 'script scheduling',
        'optm-html_min' => 'HTML minification', 'optm-ggfonts_rm' => 'Google Fonts',
        'media-lazy' => 'image lazy loading', 'media-iframe_lazy' => 'iframe lazy loading',
        'media-vpi' => 'main image preloading',
    ];

    private const array LITESPEED_FLAGS = [
        'cdn' => 'CDN rewriting', 'cdn-cloudflare' => 'Cloudflare caching',
        'optm-ggfonts_async' => 'Google Fonts', 'optm-css_font_display' => 'font display changes',
        'optm-emoji_rm' => 'emoji removal', 'optm-qs_rm' => 'query string removal',
        'discuss-avatar_cache' => 'local avatar caching', 'util-instant_click' => 'speculative loading',
        'misc-heartbeat_front' => 'frontend Heartbeat control',
        'misc-heartbeat_back' => 'admin Heartbeat control',
        'misc-heartbeat_editor' => 'editor Heartbeat control',
    ];

    /** @return list<string> Only watch options of active providers, excluding counters and transient data. */
    public static function watchedOptions(): array
    {
        $network = is_multisite() ? (array) get_site_option('active_sitewide_plugins', []) : [];
        $active = $network + array_fill_keys((array) get_option('active_plugins', []), true);
        $names = [];
        foreach ([
            'wp-optimize/wp-optimize.php' => ['wpo_minify_config', 'wp-optimize-schedule'],
            'wp-rocket/wp-rocket.php' => ['wp_rocket_settings'],
            'wp-super-minify/wp-super-minify.php' => ['wpsmy_combine_css', 'wpsmy_combine_js'],
            'ewww-image-optimizer/ewww-image-optimizer.php' => ['ewww_image_optimizer_lazy_load'],
        ] as $plugin => $options) {
            if (isset($active[$plugin])) {
                array_push($names, ...$options);
            }
        }
        if (isset($active['autoptimize/autoptimize.php'])) {
            foreach (['enable_site_config', 'css', 'js', 'html', 'css_aggregate', 'css_defer', 'js_aggregate',
                'js_forcehead', 'js_defer_not_aggregate', 'cdn_url', 'imgopt_settings', 'extra_settings'] as $name) {
                $names[] = 'autoptimize_' . $name;
            }
        }
        if (isset($active['litespeed-cache/litespeed-cache.php'])) {
            foreach (array_merge(array_keys(self::LITESPEED_GUEST), array_keys(self::LITESPEED_FLAGS), [
                'debug-disable_all', 'use_primary_settings', 'cache-rest', 'cdn-quic', 'guest', 'guest_optm', 'optm-ucss',
                'media-add_missing_sizes', 'media-lqip', 'img_optm-webp', 'img_optm-auto', 'img_optm-ori', 'optm-html_lazy',
            ]) as $name) {
                $names[] = 'litespeed.conf.' . $name;
            }
        }
        return $names;
    }

    /** @return array<string,string> Setting key to a human-readable explanation. */
    public static function detect(): array
    {
        $messages = $locks = [];
        foreach (self::owners() as $key => [$area, $provider]) {
            $locks[$key] = $messages[$area] ??= $area === 'page caching'
                ? $provider . ' detected. WPS Cache has paused page caching and preloading. This lock does not affect Redis or Memcached.'
                : $provider . ' detected. WPS Cache has paused ' . $area . ' to prevent a conflict.';
        }
        return $locks;
    }

    /** @return array<string,array{string,string}> Setting key to operation and provider. */
    public static function owners(): array
    {
        $network = is_multisite() ? (array) get_site_option('active_sitewide_plugins', []) : [];
        $active = $network + array_fill_keys((array) get_option('active_plugins', []), true);
        $features = [];
        foreach (array_intersect_key(self::PROVIDERS, $active) as $areas) {
            $provider = array_shift($areas);
            foreach ($areas as $area) {
                $features[$area] = $provider;
            }
        }
        if (isset($active['autoptimize/autoptimize.php'])) {
            $shared = isset($network['autoptimize/autoptimize.php']) && get_site_option('autoptimize_enable_site_config', 'on') !== 'on';
            $ao = static fn(string $key, mixed $default = false): mixed => $shared
                ? get_site_option('autoptimize_' . $key, $default) : get_option('autoptimize_' . $key, $default);
            foreach (['css' => 'CSS minification', 'js' => 'JavaScript minification', 'html' => 'HTML minification'] as $key => $area) {
                if ($ao($key, true)) {
                    $features[$area] = 'Autoptimize';
                }
            }
            if ($ao('css', true) && $ao('css_aggregate')) {
                $features['CSS combination'] = 'Autoptimize';
            }
            if ($ao('css', true) && $ao('css_defer')) {
                $features['asynchronous CSS'] = 'Autoptimize';
            }
            if ($ao('js', true)) {
                if ($ao('js_aggregate')) {
                    $features['JavaScript combination'] = 'Autoptimize';
                }
                if ($ao('js_aggregate') ? !$ao('js_forcehead') : $ao('js_defer_not_aggregate', true)) {
                    $features['script scheduling'] = 'Autoptimize';
                }
            }
            if ($ao('cdn_url')) {
                $features['CDN rewriting'] = 'Autoptimize';
            }
            if (!empty($ao('imgopt_settings')['autoptimize_imgopt_checkbox_field_3'])) {
                $features['image lazy loading'] = 'Autoptimize';
            }
            $extra = (array) $ao('extra_settings', []);
            if (!empty($extra['autoptimize_extra_checkbox_field_1'])) {
                $features['emoji removal'] = 'Autoptimize';
            }
            if (!empty($extra['autoptimize_extra_checkbox_field_0'])) {
                $features['query string removal'] = 'Autoptimize';
            }
            if ((int) ($extra['autoptimize_extra_radio_field_4'] ?? 0) > 1) {
                $features['Google Fonts'] = 'Autoptimize';
            }
        }
        if (isset($active['wp-optimize/wp-optimize.php'])) {
            $wpo = static fn(string $key): mixed => is_multisite() ? get_site_option($key, []) : get_option($key, []);
            if (!empty($wpo('wpo_cache_config')['enable_page_caching'])) {
                $features['page caching'] = 'WP-Optimize';
            }
            $minify = (array) $wpo('wpo_minify_config');
            if (!empty($minify['enabled'])) {
                foreach (['js' => 'JavaScript', 'css' => 'CSS'] as $key => $type) {
                    if ($minify['enable_' . $key] ?? true) {
                        if ($minify['enable_' . $key . '_minification'] ?? true) {
                            $features[$type . ' minification'] = 'WP-Optimize';
                        }
                        if (!empty($minify['enable_merging_of_' . $key])) {
                            $features[$type . ' combination'] = 'WP-Optimize';
                        }
                    }
                }
                if (($minify['enable_js'] ?? true) && (!empty($minify['enable_delay_js']) || ($minify['enable_defer_js'] ?? '') === 'all')) {
                    $features['script scheduling'] = 'WP-Optimize';
                }
                if (($minify['enable_css'] ?? true) && !empty($minify['loadcss'])) {
                    $features['asynchronous CSS'] = 'WP-Optimize';
                }
                if ($minify['html_minification'] ?? true) {
                    $features['HTML minification'] = 'WP-Optimize';
                }
                if ($minify['emoji_removal'] ?? true) {
                    $features['emoji removal'] = 'WP-Optimize';
                }
            }
            if (in_array($wpo('wp-optimize-schedule'), ['true', true, '1', 1], true)) {
                $features['scheduled database cleanup'] = 'WP-Optimize';
            }
        }
        if (isset($active['wp-super-minify/wp-super-minify.php'])) {
            foreach (['css' => 'CSS minification', 'js' => 'JavaScript minification'] as $key => $area) {
                if (get_option('wpsmy_combine_' . $key) === 'on') {
                    $features[$area] = 'WP Super Minify';
                    $features[$key === 'css' ? 'CSS combination' : 'JavaScript combination'] = 'WP Super Minify';
                }
            }
        }
        if (isset($active['ewww-image-optimizer/ewww-image-optimizer.php']) && get_option('ewww_image_optimizer_lazy_load')) {
            $features['image lazy loading'] = 'EWWW Image Optimizer';
        }
        if (isset($active['wp-rocket/wp-rocket.php'])) {
            $features['page caching'] = 'WP Rocket';
            $rocket = (array) get_option('wp_rocket_settings', []);
            foreach (['minify_css' => 'CSS minification', 'minify_concatenate_css' => 'CSS combination',
                'remove_unused_css' => 'unused CSS removal', 'async_css' => 'asynchronous CSS',
                'minify_concatenate_js' => 'JavaScript combination', 'lazyload_iframes' => 'iframe lazy loading',
                'lazyload_css_bg_img' => 'background lazy loading', 'image_dimensions' => 'image sizing',
                'minify_js' => 'JavaScript minification', 'delay_js' => 'script scheduling',
                'defer_all_js' => 'script scheduling', 'lazyload' => 'image lazy loading', 'cdn' => 'CDN rewriting',
                'schedule_automatic_cleanup' => 'scheduled database cleanup'] as $flag => $area) {
                if (!empty($rocket[$flag])) {
                    $features[$area] = 'WP Rocket';
                }
            }
        }

        if (isset($active['litespeed-cache/litespeed-cache.php'])) {
            $features += self::liteSpeed(isset($network['litespeed-cache/litespeed-cache.php']));
        }
        if (isset($active['wp-fastest-cache/wpFastestCache.php'])) {
            $raw = get_option('WpFastestCache', '');
            $flags = is_string($raw) ? json_decode($raw, true) : (array) $raw;
            // WP Fastest Cache also runs standalone asset optimizations.
            // Its page writer checks the presence of this specific switch.
            if (isset($flags['wpFastestCacheStatus'])) {
                $features['page caching'] = 'WP Fastest Cache';
            }
            foreach (['CombineCss' => 'CSS combination', 'MinifyCss' => 'CSS minification',
                'CombineJs' => 'JavaScript combination', 'MinifyJs' => 'JavaScript minification',
                'MinifyCssPowerFul' => 'CSS minification', 'CombineJsPowerFul' => 'JavaScript combination',
                'MinifyHtmlPowerFul' => 'HTML minification', 'RenderBlockingCss' => 'asynchronous CSS',
                'RenderBlocking' => 'script scheduling', 'DelayJS' => 'script scheduling', 'MinifyHtml' => 'HTML minification',
                'DisableEmojis' => 'emoji removal', 'LazyLoad' => 'image lazy loading', 'GoogleFonts' => 'Google Fonts'] as $flag => $area) {
                if (!empty($flags['wpFastestCache' . $flag])) {
                    $features[$area] = 'WP Fastest Cache';
                }
            }
        }
        if (isset($active['w3-total-cache/w3-total-cache.php']) && class_exists(\W3TC\Dispatcher::class, false)) {
            $features += self::w3TotalCache(\W3TC\Dispatcher::config());
        }
        $file = WP_CONTENT_DIR . '/advanced-cache.php';
        if (!isset($features['page caching']) && (is_link($file)
            || (file_exists($file) && !(new DropInManager(dirname(__DIR__, 2) . '/includes', WP_CONTENT_DIR))->owns('advanced-cache.php')))) {
            $features['page caching'] = 'An external advanced-cache.php file';
        }
        $locks = [];
        foreach ($features as $area => $provider) {
            $owner = [$area, $provider];
            foreach (self::FIELDS[$area] as $pattern) {
                if (!str_ends_with($pattern, '*')) {
                    $locks[$pattern] = $owner;
                    continue;
                }
                $prefix = substr($pattern, 0, -1);
                foreach (Settings::defaults() as $key => $_) {
                    if (str_starts_with($key, $prefix)) {
                        $locks[$key] = $owner;
                    }
                }
            }
        }
        // One exclusion list serves both operations. Keep it editable while either is available.
        foreach (['css', 'js'] as $type) {
            if (isset($locks[$type . '_minify'], $locks[$type . '_combine'])) {
                $locks['excluded_' . $type . '_minify'] = $locks[$type . '_minify'];
            }
        }
        return $locks;
    }

    /** @return array<string,string> */
    private static function liteSpeed(bool $network): array
    {
        $primary = $network && !is_main_site() && get_site_option('litespeed.conf.use_primary_settings', false);
        $read = static function (string $key) use ($primary, $network): mixed {
            $name = 'litespeed.conf.' . $key;
            if ($network && in_array($key, ['guest', 'debug-disable_all', 'img_optm-webp'], true)) {
                return get_site_option($name, false);
            }
            return $primary ? get_blog_option(get_main_site_id(), $name, false) : get_option($name, false);
        };
        if ($read('debug-disable_all')) {
            return [];
        }
        $features = [];
        $name = 'LiteSpeed Cache';
        $page = (int) $read('cache');
        $inherit = $page === 2 && is_multisite() && (!$network || get_site_option('litespeed.conf.cache', false));
        if ($page === 1 || $inherit || $read('cdn-quic')) {
            $features['page caching'] = $name;
            if ($read('cache-rest')) {
                $features['REST caching'] = $name;
            }
        }
        // Guest Optimization forces the following rewrites even when their individual switches are off.
        $guest = $read('guest') && $read('guest_optm');
        foreach (self::LITESPEED_GUEST as $flag => $area) {
            if ($guest || $read($flag)) {
                $features[$area] = $name;
            }
        }
        if ($guest || (isset($features['CSS combination']) && $read('optm-ucss'))) {
            $features['unused CSS removal'] = $name;
        }
        if (isset($features['image lazy loading'])) {
            if ($guest || $read('media-add_missing_sizes')) {
                $features['image sizing'] = $name;
            }
            if ($read('media-lqip')) {
                $features['image placeholders'] = $name;
            }
        }
        $format = (int) $read('img_optm-webp');
        if ($format === 1 || $format === 2) {
            $features[$format === 2 ? 'AVIF conversion' : 'WebP conversion'] = $name;
        }
        if ($read('img_optm-auto') && $read('img_optm-ori')) {
            $features['image processing'] = $name;
        }
        // LiteSpeed stores an empty selector list as the string "[]".
        $selectors = $read('optm-html_lazy');
        if (is_string($selectors) ? json_decode($selectors, true) : $selectors) {
            $features['delayed rendering'] = $name;
        }
        foreach (self::LITESPEED_FLAGS as $flag => $area) {
            if ($read($flag)) {
                $features[$area] = $name;
            }
        }
        return $features;
    }

    /** @return array<string,string> */
    private static function w3TotalCache(\W3TC\Config $config): array
    {
        $features = [];
        $name = 'W3 Total Cache';
        foreach (['pgcache.enabled' => 'page caching', 'cdn.enabled' => 'CDN rewriting',
            'varnish.enabled' => 'Varnish purging', 'jquerymigrate.disabled' => 'jQuery Migrate removal'] as $flag => $area) {
            if ($config->get_boolean($flag)) {
                $features[$area] = $name;
            }
        }
        if (isset($features['page caching']) && $config->get_string('pgcache.rest') === 'cache') {
            $features['REST caching'] = $name;
        }
        if ($config->get_boolean('browsercache.enabled') && $config->get_boolean('browsercache.cssjs.querystring')) {
            $features['query string removal'] = $name;
        }
        if ($config->get_boolean('lazyload.enabled')) {
            if ($config->get_boolean('lazyload.process_img')) {
                $features['image lazy loading'] = $name;
            }
            if ($config->get_boolean('lazyload.process_background')) {
                $features['background lazy loading'] = $name;
            }
        }
        if ($config->is_extension_active('cloudflare')) {
            $features['Cloudflare caching'] = $name;
        }
        if ($config->is_extension_active('imageservice')) {
            $images = $config->get_array('imageservice');
            if (!empty($images['webp'])) {
                $features['WebP conversion'] = $name;
            }
            if (!empty($images['avif'])) {
                $features['AVIF conversion'] = $name;
            }
        }
        if (!$config->get_boolean('minify.enabled')) {
            return $features;
        }
        if ($config->get_boolean('minify.html.enable')) {
            $features['HTML minification'] = $name;
        }
        $auto = $config->get_boolean('minify.auto');
        foreach (['css' => 'CSS', 'js' => 'JavaScript'] as $type => $label) {
            $key = 'minify.' . $type . '.';
            if (!$config->get_boolean($key . 'enable')) {
                continue;
            }
            $positions = $auto ? ['header', 'body'] : self::manualPositions($config->get_array($key . 'groups'));
            if (!$positions) {
                continue;
            }
            $method = $config->get_string($key . 'method');
            if (!$auto && $type === 'js') {
                // Manual mode has a separate "Combine only" radio per placement.
                $method = 'combine';
                foreach ($positions as $position) {
                    if (!$config->get_boolean($key . 'combine.' . $position)) {
                        $method = 'both';
                        break;
                    }
                }
            }
            if ($method !== 'combine') {
                $features[$label . ' minification'] = $name;
            }
            if ($method !== 'minify' || !$auto) {
                $features[$label . ' combination'] = $name;
            }
            if ($type === 'js') {
                foreach ($positions as $position) {
                    if (!in_array($config->get_string($key . $position . '.embed_type'), ['', 'blocking'], true)) {
                        $features['script scheduling'] = $name;
                    }
                }
            }
        }
        return $features;
    }

    /** @return list<string> W3TC stores manual file groups by theme, template and placement. */
    private static function manualPositions(array $groups): array
    {
        if (!$groups || !class_exists(\W3TC\Util_Theme::class)) {
            return [];
        }
        $theme = \W3TC\Util_Theme::get_theme_key(get_theme_root(), get_template(), get_stylesheet());
        $positions = [];
        foreach ($groups[$theme] ?? [] as $template) {
            foreach (['include' => 'header', 'include-body' => 'body', 'include-footer' => 'footer'] as $key => $position) {
                if (!empty($template[$key]['files'])) {
                    $positions[$position] = true;
                }
            }
        }
        return array_keys($positions);
    }

    /** A locked controller has the same value in the form and on the frontend. */
    public static function pausedValue(string $key): mixed
    {
        $default = Settings::defaults()[$key];
        return $key === 'preload_interval' ? 'disabled' : (is_bool($default) ? false : $default);
    }

    /** Mask only effective values. Removing the competing plugin restores the saved preferences. */
    public static function effective(array $values): array
    {
        foreach (self::owners() as $key => $_) {
            $values[$key] = self::pausedValue($key);
        }
        return $values;
    }
}
