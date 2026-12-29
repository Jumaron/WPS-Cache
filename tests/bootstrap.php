<?php

declare(strict_types=1);

require_once __DIR__ . '/phpstan-bootstrap.php';
require_once WPSC_PLUGIN_DIR . 'autoload.php';
if (!is_dir(WP_CONTENT_DIR)) {
    @mkdir(WP_CONTENT_DIR, 0755, true);
}

require_once __DIR__ . '/Framework/WordPress.php';
