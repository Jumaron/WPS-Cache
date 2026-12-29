<?php

/**
 * Plugin Name: WPS-Cache
 * Plugin URI: https://github.com/Jumaron/WPS-Cache
 * Description: Free and Open-Source High-performance caching solution with Redis, Varnish, and HTML cache support.
 * Version: 0.4.0-dev.3
 * Requires at least: 6.3
 * Requires PHP: 8.3
 * Author: Jumaron
 * License: GPL v2 or later
 * Text Domain: wps-cache
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

if (PHP_VERSION_ID < 80300) {
    add_action('admin_notices', static function (): void {
        $message = sprintf(
            esc_html__(
                'WPS-Cache requires PHP 8.3+. You are running PHP %s. The plugin has been disabled.',
                'wps-cache',
            ),
            PHP_VERSION,
        );
        echo '<div class="notice notice-error"><p>' . $message . '</p></div>';
    });
    return;
}

define('WPSC_VERSION', '0.4.0-dev.3');
define('WPSC_PLUGIN_FILE', __FILE__);
define('WPSC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WPSC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WPSC_CACHE_DIR', WP_CONTENT_DIR . '/cache/wps-cache/');

require_once __DIR__ . '/autoload.php';

try {
    \WPSCache\Bootstrap\Application::boot();
} catch (\Throwable $exception) {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('[WPS-Cache] Bootstrap failed: ' . $exception->getMessage());
    }
}
