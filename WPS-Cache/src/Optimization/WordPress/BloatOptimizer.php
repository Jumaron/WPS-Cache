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
        add_action('init', [$this, 'configureHeartbeat']);

        if (!empty($this->settings['bloat_remove_query_strings'])) {
            add_filter('style_loader_src', [$this, 'removeQueryString']);
            add_filter('script_loader_src', [$this, 'removeQueryString']);
        }
    }

    public function runTweaks(): void
    {
        if (!empty($this->settings['bloat_disable_emojis'])) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_action('wp_print_styles', 'print_emoji_styles');
            remove_action('admin_print_styles', 'print_emoji_styles');
            remove_filter('the_content_feed', 'wp_staticize_emoji');
            remove_filter('comment_text_rss', 'wp_staticize_emoji');
            remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
        }

        if (!empty($this->settings['bloat_disable_embeds'])) {
            remove_action('wp_head', 'wp_oembed_add_host_js');
            remove_action('wp_head', 'wp_oembed_add_discovery_links');
            add_filter('tiny_mce_plugins', static fn(array $plugins): array => array_diff($plugins, ['wpembed']));
            add_filter('rewrite_rules_array', static function ($rules) {
                foreach ($rules as $rule => $rewrite) {
                    if (str_contains($rewrite, 'embed=true')) {
                        unset($rules[$rule]);
                    }
                }
                return $rules;
            });
        }

        if (!empty($this->settings['bloat_disable_xmlrpc'])) {
            add_filter('xmlrpc_enabled', '__return_false');
            add_filter('wp_headers', static function ($headers) {
                unset($headers['X-Pingback']);
                return $headers;
            });
        }

        if (!empty($this->settings['bloat_disable_user_enumeration'])) {
            add_action('template_redirect', static function () {
                if (is_author()) {
                    wp_redirect(home_url(), 301);
                    exit;
                }
            });

            add_filter('rest_endpoints', static function ($endpoints) {
                if (is_user_logged_in()) {
                    return $endpoints;
                }
                foreach ($endpoints as $route => $endpoint) {
                    if (str_starts_with($route, '/wp/v2/users')) {
                        unset($endpoints[$route]);
                    }
                }
                return $endpoints;
            });
        }

        if (!empty($this->settings['bloat_hide_wp_version'])) {
            remove_action('wp_head', 'wp_generator');
            add_filter('the_generator', '__return_empty_string');
        }

        if (!empty($this->settings['bloat_remove_wlw_rsd'])) {
            remove_action('wp_head', 'rsd_link');
            remove_action('wp_head', 'wlwmanifest_link');
        }

        if (!empty($this->settings['bloat_remove_shortlink'])) {
            remove_action('wp_head', 'wp_shortlink_wp_head');
        }

        if (!empty($this->settings['bloat_disable_rss'])) {
            remove_action('wp_head', 'feed_links', 2);
            remove_action('wp_head', 'feed_links_extra', 3);
        }

        if (!empty($this->settings['bloat_disable_self_pingbacks'])) {
            add_action('pre_ping', static function (&$links) {
                $home = get_option('home');
                foreach ($links as $index => $link) {
                    if (str_starts_with($link, $home)) {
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
            foreach (['woocommerce', 'wc-add-to-cart', 'wc-cart-fragments'] as $handle) {
                wp_dequeue_script($handle);
            }
        } elseif (!empty($this->settings['woo_disable_cart_fragments'])) {
            wp_dequeue_script('wc-cart-fragments');
        }
    }

    private function isCommercePage(): bool
    {
        return (function_exists('is_woocommerce') && is_woocommerce())
            || (function_exists('is_cart') && is_cart())
            || (function_exists('is_checkout') && is_checkout())
            || (function_exists('is_account_page') && is_account_page());
    }

    public function configureHeartbeat(): void
    {
        $interval = max(15, min(120, (int) ($this->settings['heartbeat_frequency'] ?? 15)));
        add_filter('heartbeat_settings', static function (array $settings) use ($interval): array {
            $settings['interval'] = $interval;
            return $settings;
        });

        global $pagenow;
        $disabled = is_admin()
            ? ((!empty($this->settings['heartbeat_disable_admin']) && !defined('DOING_AJAX'))
                || (!empty($this->settings['heartbeat_disable_dashboard']) && $pagenow === 'index.php')
                || (!empty($this->settings['heartbeat_disable_editor']) && in_array($pagenow, ['post.php', 'post-new.php'], true)))
            : !empty($this->settings['heartbeat_disable_frontend']);
        if ($disabled) {
            wp_deregister_script('heartbeat');
        }
    }

    public function removeQueryString(string $src): string
    {
        return str_contains($src, '?ver=') || str_contains($src, '&ver=') ? remove_query_arg('ver', $src) : $src;
    }
}
