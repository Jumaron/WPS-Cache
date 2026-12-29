<?php

declare(strict_types=1);

namespace WPSCache\Integration\WooCommerce;

use WPSCache\Config\Settings;

final readonly class CacheBypass
{
    private bool $enabled;

    /** @param Settings|array<string, mixed> $settings */
    public function __construct(Settings|array $settings)
    {
        $this->enabled = $settings instanceof Settings ? $settings->enabled('woo_support') : !empty($settings['woo_support']);
    }

    public function shouldBypass(): bool
    {
        // WooCommerce may load after WPS-Cache, so check it at request time.
        if (!$this->enabled || !class_exists('WooCommerce', false)) {
            return false;
        }

        // The initial buffer can start before WordPress has resolved its query.
        $queryReady = !function_exists('did_action') || did_action('wp') > 0;
        if ($queryReady && $this->isCommercePage()) {
            return true;
        }
        if (str_contains($_SERVER['REQUEST_URI'] ?? '', '/wc-api/')
            || !empty($_COOKIE['woocommerce_items_in_cart'])
            || !empty($_COOKIE['woocommerce_cart_hash'])) {
            return true;
        }

        foreach ($_COOKIE as $name => $_) {
            if (str_starts_with((string) $name, 'wp_woocommerce_session_')) {
                return true;
            }
        }
        return false;
    }

    private function isCommercePage(): bool
    {
        return (function_exists('is_cart') && is_cart())
            || (function_exists('is_checkout') && is_checkout())
            || (function_exists('is_account_page') && is_account_page());
    }
}
