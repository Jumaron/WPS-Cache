<?php

declare(strict_types=1);

namespace WPSCache\Optimization\WordPress;

use WPSCache\Contracts\Module;

/** Remove optional WordPress features and tune per-screen Heartbeat behavior. */
final readonly class BloatOptimizer implements Module
{
    /** @param array<string, mixed> $settings */
    public function __construct(private array $settings)
    {
    }

    public function id(): string
    {
        return 'wordpress-tweaks';
    }

    public function boot(): void
    {
        add_action('init', [$this, 'runTweaks']);
        // The script registry can be initialized before init by another plugin.
        $this->configureHeartbeat();

        // Admin screens rely on versioned assets to pick up changes after an upgrade.
        if (!empty($this->settings['bloat_remove_query_strings']) && !is_admin() && ($GLOBALS['pagenow'] ?? '') !== 'wp-login.php') {
            add_filter('style_loader_src', [$this, 'removeQueryString']);
            add_filter('script_loader_src', [$this, 'removeQueryString']);
        }
    }

    public function runTweaks(): void
    {
        if (!empty($this->settings['bloat_disable_emojis'])) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('embed_head', 'print_emoji_detection_script');
            remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
            remove_action('enqueue_embed_scripts', 'wp_enqueue_emoji_styles');
            // WordPress 6.3 still prints these directly.
            remove_action('wp_print_styles', 'print_emoji_styles');
            if (is_admin()) {
                // Core registers admin-filters.php after the public init hook.
                add_action('admin_init', static function (): void {
                    remove_action('admin_print_scripts', 'print_emoji_detection_script');
                    remove_action('admin_enqueue_scripts', 'wp_enqueue_emoji_styles');
                    remove_action('admin_print_styles', 'print_emoji_styles');
                });
            }
            remove_filter('the_content_feed', 'wp_staticize_emoji');
            remove_filter('comment_text_rss', 'wp_staticize_emoji');
            remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
        }

        if (!empty($this->settings['bloat_disable_embeds'])) {
            remove_action('wp_head', 'wp_oembed_add_host_js');
            remove_filter('embed_oembed_html', 'wp_maybe_enqueue_oembed_host_js');
            remove_action('wp_head', 'wp_oembed_add_discovery_links', 4);
            remove_action('wp_head', 'wp_oembed_add_discovery_links');
            add_filter('tiny_mce_plugins', static fn(array $plugins): array => array_diff($plugins, ['wpembed']));
        }

        if (!empty($this->settings['bloat_disable_xmlrpc'])) {
            add_filter('xmlrpc_enabled', static fn(): bool => false);
            add_filter('wp_headers', static function (array $headers): array {
                unset($headers['X-Pingback']);
                return $headers;
            });
        }

        if (!empty($this->settings['bloat_disable_user_enumeration'])) {
            add_action('template_redirect', static function (): void {
                if (is_author() && wp_safe_redirect(home_url('/'))) {
                    exit;
                }
            }, 1); // Run before core redirects author IDs to their canonical slug.

            add_filter('rest_endpoints', static function (array $endpoints): array {
                if (is_user_logged_in()) {
                    return $endpoints;
                }
                foreach ($endpoints as $route => $endpoint) {
                    if ($route === '/wp/v2/users' || str_starts_with((string) $route, '/wp/v2/users/')) {
                        unset($endpoints[$route]);
                    }
                }
                return $endpoints;
            });
        }

        if (!empty($this->settings['bloat_hide_wp_version'])) {
            remove_action('wp_head', 'wp_generator');
            add_filter('the_generator', static fn(): string => '');
        }

        if (!empty($this->settings['bloat_remove_wlw_rsd'])) {
            remove_action('wp_head', 'rsd_link');
        }

        if (!empty($this->settings['bloat_remove_shortlink'])) {
            remove_action('wp_head', 'wp_shortlink_wp_head');
            remove_action('template_redirect', 'wp_shortlink_header', 11);
        }

        if (!empty($this->settings['bloat_disable_rss'])) {
            remove_action('wp_head', 'feed_links', 2);
            remove_action('wp_head', 'feed_links_extra', 3);
        }

        if (!empty($this->settings['bloat_disable_self_pingbacks'])) {
            add_action('pre_ping', static function (array &$links): void {
                $home = parse_url(home_url('/'));
                if (empty($home['host'])) {
                    return;
                }
                $base = rtrim($home['path'] ?? '', '/') . '/';
                foreach ($links as $index => $link) {
                    $url = parse_url($link);
                    if (strcasecmp($url['host'] ?? '', $home['host']) === 0
                        && ($url['port'] ?? null) === ($home['port'] ?? null)
                        && str_starts_with(rtrim($url['path'] ?? '', '/') . '/', $base)) {
                        unset($links[$index]);
                    }
                }
            });
        }

        if (!is_admin() && (!empty($this->settings['bloat_remove_jquery_migrate'])
            || !empty($this->settings['bloat_remove_dashicons']) || !empty($this->settings['woo_disable_cart_fragments'])
            || !empty($this->settings['woo_unload_assets']))) {
            add_action('wp_enqueue_scripts', $this->unloadAssets(...), 99);
        }
    }

    private function unloadAssets(): void
    {
        if (!empty($this->settings['bloat_remove_jquery_migrate'])) {
            global $wp_scripts;
            $jquery = $wp_scripts->registered['jquery'] ?? null;
            if (!empty($jquery->deps)) {
                $jquery->deps = array_diff($jquery->deps, ['jquery-migrate']);
            }
        }
        if (!empty($this->settings['bloat_remove_dashicons']) && !is_user_logged_in()) {
            wp_dequeue_style('dashicons');
        }

        if (!empty($this->settings['woo_unload_assets']) && !$this->isCommercePage()) {
            foreach (['woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen'] as $handle) {
                wp_dequeue_style($handle);
            }
            foreach (['woocommerce', 'wc-add-to-cart'] as $handle) {
                wp_dequeue_script($handle);
            }
        }
        // Since WooCommerce 7.8 the classic mini-cart can request this on any page.
        if (!empty($this->settings['woo_disable_cart_fragments'])) {
            wp_dequeue_script('wc-cart-fragments');
            add_action('wp_print_footer_scripts', static function (): void {
                wp_dequeue_script('wc-cart-fragments');
            }, 1);
        }
    }

    private function isCommercePage(): bool
    {
        if ((function_exists('is_woocommerce') && is_woocommerce())
            || (function_exists('is_cart') && is_cart())
            || (function_exists('is_checkout') && is_checkout())
            || (function_exists('is_account_page') && is_account_page())) {
            return true;
        }

        // A product grid or add-to-cart button can live on an ordinary landing page.
        $content = $GLOBALS['post']->post_content ?? '';
        return str_contains($content, '<!-- wp:woocommerce/')
            || (str_contains($content, '[') && preg_match('/\[(?:woocommerce_\w+|product(?:s|_\w+)?|\w+_products|add_to_cart(?:_url)?|shop_messages)\b/', $content) === 1);
    }

    public function configureHeartbeat(): void
    {
        global $pagenow;
        $admin = is_admin();
        $disabled = $admin
            ? (!empty($this->settings['heartbeat_disable_admin'])
                || (!empty($this->settings['heartbeat_disable_dashboard']) && $pagenow === 'index.php')
                || (!empty($this->settings['heartbeat_disable_editor']) && in_array($pagenow, ['post.php', 'post-new.php'], true)))
            : !empty($this->settings['heartbeat_disable_frontend']);
        if ($disabled) {
            if ($admin) {
                // The session dialog listens for Heartbeat ticks. Enqueuing it without
                // its dependency triggers a missing-script notice on recent WordPress.
                remove_action('admin_enqueue_scripts', 'wp_auth_check_load');
            }
            // Avoid initializing the entire script registry on REST, cron and AJAX requests.
            add_action($admin ? 'admin_enqueue_scripts' : 'wp_enqueue_scripts', static function (): void {
                wp_deregister_script('heartbeat');
            }, 99);
            return;
        }

        $interval = max(15, min(120, (int) ($this->settings['heartbeat_frequency'] ?? 60)));
        if ($interval !== 60) {
            add_filter('heartbeat_settings', static function (array $settings) use ($interval): array {
                $settings['interval'] = $interval;
                return $settings;
            });
        }
    }

    public function removeQueryString(string $src): string
    {
        if (!str_contains($src, '?ver=') && !str_contains($src, '&ver=')) {
            return $src;
        }

        // Avoid changing external URLs or re-encoding unrelated keys, repeated values and fragments.
        $host = parse_url($src, PHP_URL_HOST);
        if ($host !== null && strcasecmp((string) $host, (string) parse_url(site_url(), PHP_URL_HOST)) !== 0) {
            return $src;
        }
        [$url, $fragment] = array_pad(explode('#', $src, 2), 2, null);
        if (!str_contains($url, '?')) {
            return $src;
        }
        [$path, $query] = explode('?', $url, 2);
        $args = array_filter(explode('&', $query), static fn(string $part): bool => !str_starts_with($part, 'ver='));
        return $path . ($args ? '?' . implode('&', $args) : '') . ($fragment !== null ? '#' . $fragment : '');
    }
}
