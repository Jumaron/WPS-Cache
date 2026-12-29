<?php

declare(strict_types=1);

// Shared by the plugin, standalone uninstall and tests. Drop-ins must stay self-contained.
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'WPSCache\\')) {
        return;
    }

    $relative = substr($class, 9);
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative)) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
