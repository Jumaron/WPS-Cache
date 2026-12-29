<?php

declare(strict_types=1);

// Shared constants for the CLI test environment and static analysis.
defined('ABSPATH') || define('ABSPATH', __DIR__ . '/.tmp/wp/');
defined('WP_CONTENT_DIR') || define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
defined('WPSC_PLUGIN_FILE') || define('WPSC_PLUGIN_FILE', dirname(__DIR__) . '/WPS-Cache/wps-cache.php');
defined('WPSC_PLUGIN_DIR') || define('WPSC_PLUGIN_DIR', dirname(__DIR__) . '/WPS-Cache/');
defined('WPSC_PLUGIN_URL') || define('WPSC_PLUGIN_URL', 'https://example.test/wp-content/plugins/WPS-Cache/');
defined('WPSC_CACHE_DIR') || define('WPSC_CACHE_DIR', WP_CONTENT_DIR . '/cache/wps-cache/');
defined('MINUTE_IN_SECONDS') || define('MINUTE_IN_SECONDS', 60);
defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
defined('WEEK_IN_SECONDS') || define('WEEK_IN_SECONDS', 604800);

defined('MONTH_IN_SECONDS') || define('MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS);

if (!defined('WPSC_VERSION')) {
    $entry = file_get_contents(WPSC_PLUGIN_FILE);
    preg_match('/^\s*\* Version:\s*(\S+)/m', $entry, $matches);
    define('WPSC_VERSION', $matches[1]);
}
