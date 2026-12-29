<?php

declare(strict_types=1);

namespace WPSCache\Config;

/**
 * Immutable, normalized plugin configuration.
 */
final readonly class Settings
{
    public const string OPTION = 'wpsc_settings';

    private const array DEFAULTS = [
        'html_cache' => true,
        'cache_lifetime' => 3600,
        'preload_interval' => 'daily',
        'preload_source' => 'sitemap',
        'preload_concurrency' => 2,
        'preload_batch_size' => 25,
        'excluded_urls' => [],
        'cache_query_mode' => 'variants',
        'cache_query_allowlist' => [],
        'cache_query_denylist' => ['add-to-cart', 'wp_nonce', 'preview'],
        'cache_ignored_query_params' => ['utm_*', 'fbclid', 'gclid', 'dclid', 'msclkid', '_ga'],
        'cache_bypass_cookies' => [],
        'cache_bypass_user_agents' => [],
        'cache_device_mode' => 'mobile',
        'cache_logged_in_roles' => [],
        'cache_feeds' => false,
        'cache_search' => false,
        'cache_stale_ttl' => 300,
        'cache_regeneration_lock' => 30,
        'rest_cache' => false,
        'rest_cache_ttl' => 300,
        'rest_cache_routes' => [],
        'fragment_hole_punch' => false,
        'redis_cache' => false,
        'redis_host' => '127.0.0.1',
        'redis_port' => 6379,
        'redis_db' => 0,
        'redis_password' => '',
        'redis_prefix' => 'wpsc:',
        'redis_tls' => false,
        'memcached_cache' => false,
        'memcached_host' => '127.0.0.1',
        'memcached_port' => 11211,
        'memcached_prefix' => 'wpsc:',
        'memcached_persistent_id' => 'wps-cache',
        'varnish_cache' => false,
        'varnish_host' => '127.0.0.1',
        'varnish_port' => 6081,
        'nginx_cache' => false,
        'nginx_host' => '127.0.0.1',
        'nginx_port' => 80,
        'nginx_purge_path' => '/purge',
        'css_minify' => false,
        'css_combine' => false,
        'css_async' => false,
        'css_linked_prune' => false,
        'css_rendered_profiles' => false,
        'css_critical_rendered' => false,
        'css_profile_retention' => 30,
        'excluded_css_minify' => [],
        'remove_unused_css' => false,
        'css_safelist' => [],
        'js_minify' => false,
        'js_combine' => false,
        'excluded_js_minify' => [],
        'js_defer' => false,
        'js_delay' => false,
        'js_defer_inline' => false,
        'js_delay_timeout' => 8000,
        'js_delay_strategy' => 'interaction',
        'excluded_js_execution' => ['jquery.js', 'jquery.min.js'],
        'speculative_loading' => false,
        'html_minify' => false,
        'lazy_render_selectors' => [],
        'asset_unload_rules' => [],
        'dns_prefetch_urls' => [],
        'preconnect_urls' => [],
        'resource_preload_urls' => [],
        'self_host_asset_urls' => [],
        'optimization_safe_mode' => false,
        'media_lazy_load' => true,
        'media_lazy_backgrounds' => false,
        'media_lazy_load_iframes' => true,
        'media_lazy_load_video' => true,
        'media_lazy_load_exclude_count' => 3,
        'media_add_dimensions' => false,
        'media_youtube_facade' => false,
        'media_vimeo_facade' => false,
        'media_maps_facade' => false,
        'media_lcp_preload' => true,
        'media_lqip' => false,
        'media_responsive_images' => true,
        'image_optimize_upload' => false,
        'image_quality' => 82,
        'image_lossless' => false,
        'image_backup_originals' => true,
        'image_preserve_original_file' => false,
        'image_max_width' => 2560,
        'image_max_height' => 2560,
        'image_generate_webp' => true,
        'image_generate_avif' => false,
        'image_preserve_exif' => false,
        'image_smart_crop' => false,
        'image_optimize_sizes' => [],
        'image_exclusions' => [],
        'image_custom_folders' => [],
        'image_watermark_id' => 0,
        'image_ai_alt_provider' => false,
        'image_ai_alt_openai' => false,
        'openai_api_key' => '',
        'openai_vision_model' => 'gpt-5.6',
        'media_offload_provider' => false,
        'media_offload_delete_local' => false,
        'media_offload_s3' => false,
        'media_offload_endpoint' => 'https://s3.amazonaws.com',
        'media_offload_region' => 'us-east-1',
        'media_offload_bucket' => '',
        'media_offload_access_key' => '',
        'media_offload_secret_key' => '',
        'media_offload_public_url' => '',
        'image_background_optimization' => false,
        'image_background_batch_size' => 10,
        'image_adaptive_delivery' => false,
        'image_adaptive_quality' => 82,
        'image_adaptive_max_width' => 2560,
        'font_localize_google' => false,
        'font_display_swap' => true,
        'font_preload_urls' => [],
        'font_auto_preload_localized' => false,
        'font_system_stack' => false,
        'font_subset_text' => '',
        'gravatar_local_cache' => false,
        'cdn_enable' => false,
        'cdn_url' => '',
        'cdn_css_url' => '',
        'cdn_js_url' => '',
        'cdn_media_url' => '',
        'cf_enable' => false,
        'cf_api_token' => '',
        'cf_zone_id' => '',
        'cf_edge_cache' => false,
        // Keep core features, editor dependencies and asset versions unless explicitly changed.
        'bloat_disable_emojis' => false,
        'bloat_disable_embeds' => false,
        'bloat_disable_xmlrpc' => false,
        'bloat_disable_user_enumeration' => false,
        'bloat_hide_wp_version' => false,
        'bloat_remove_wlw_rsd' => false,
        'bloat_remove_shortlink' => false,
        'bloat_disable_rss' => false,
        'bloat_disable_self_pingbacks' => false,
        'bloat_remove_jquery_migrate' => false,
        'bloat_remove_dashicons' => false,
        'bloat_remove_query_strings' => false,
        'woo_disable_cart_fragments' => false,
        'woo_unload_assets' => false,
        'heartbeat_frequency' => 60,
        'heartbeat_disable_admin' => false,
        'heartbeat_disable_dashboard' => false,
        'heartbeat_disable_editor' => false,
        'heartbeat_disable_frontend' => false,
        'enable_metrics' => true,
        'metrics_retention' => 14,
        'rum_enable' => false,
        'uptime_monitor' => false,
        'uptime_interval' => 'hourly',
        'uptime_heartbeat_url' => '',
        'pagespeed_api_key' => '',
        'pagespeed_strategy' => 'mobile',
        'db_schedule' => 'disabled',
        'db_clean_revisions' => true,
        'db_clean_auto_drafts' => true,
        'db_clean_trashed_posts' => true,
        'db_clean_spam_comments' => true,
        'db_clean_trashed_comments' => true,
        'db_clean_expired_transients' => true,
        'db_clean_all_transients' => false,
        'db_clean_optimize_tables' => false,
        'db_clean_orphan_postmeta' => false,
        'db_clean_orphan_commentmeta' => false,
        'db_clean_orphan_termmeta' => false,
        'db_clean_orphan_usermeta' => false,
        'woo_support' => true,
        'settings_preset' => 'balanced',
        'multisite_mode' => 'site',
    ];

    /** @var array<string, mixed> */
    private array $values;

    /** @param array<string, mixed> $values */
    public function __construct(array $values = [])
    {
        $this->values = $values === [] ? self::DEFAULTS : array_replace(self::DEFAULTS, $values);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $fallback = null): mixed
    {
        return $this->values[$key] ?? $fallback;
    }

    public function enabled(string $key): bool
    {
        return !empty($this->values[$key]);
    }

    public function integer(string $key): int
    {
        return (int) ($this->values[$key] ?? 0);
    }

    public function string(string $key): string
    {
        $value = $this->values[$key] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }

    public function cacheLifetime(): int
    {
        return max(60, min(31536000, $this->integer('cache_lifetime')));
    }

    /** @return list<string> */
    public function bypassCookies(bool $includeCommerce = false): array
    {
        $cookies = ['wordpress_logged_in_', 'wp-postpass_', 'comment_author_'];
        if (defined('LOGGED_IN_COOKIE') && LOGGED_IN_COOKIE !== '' && !str_contains(LOGGED_IN_COOKIE, 'wordpress_logged_in_')) {
            $cookies[] = LOGGED_IN_COOKIE;
        }
        if ($includeCommerce || $this->enabled('woo_support')) {
            array_push($cookies, 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_');
        }
        return array_values(array_unique([...$cookies, ...$this->strings('cache_bypass_cookies')]));
    }

    /** @return list<string> */
    public function strings(string $key): array
    {
        $value = $this->values[$key] ?? [];

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
