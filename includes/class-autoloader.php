<?php

declare(strict_types=1);

/**
 * PSR-4 autoloader fallback used when Composer's autoloader is unavailable.
 *
 * Maps the namespace prefix `FluxImporter\` to the plugin's `src/` directory.
 */

if (! defined('ABSPATH')) {
    exit;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'FluxImporter\\';
    $baseDir = __DIR__ . '/../src/';

    if (0 !== strpos($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = $baseDir . str_replace('\\', '/', $relative) . '.php';

    if (is_readable($file)) {
        require $file;
    }
});
