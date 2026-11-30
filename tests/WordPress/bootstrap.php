<?php

declare(strict_types=1);

/**
 * Bootstrap for the real-WordPress suite (`npm run test:wp`).
 *
 * It runs inside wp-env's `tests-cli` container, where WordPress is installed with this plugin active. Loading
 * `wp-load.php` boots that install exactly as a request would, so the tests see the real WordPress functions,
 * hooks and database instead of the stubs that `tests/bootstrap.php` provides for the unit suite.
 */

$wpLoad = getenv('FLUX_IMPORTER_WP_LOAD') ?: '/var/www/html/wp-load.php';

if (! is_file($wpLoad)) {
    fwrite(STDERR, "WordPress not found at {$wpLoad}. Run this suite with `npm run test:wp`.\n");
    exit(1);
}

// PHPUnit includes this file inside a method, so the globals WordPress sets at file scope must be declared here.
global $wpdb, $current_site, $current_blog, $wp_rewrite, $shortcode_tags, $wp, $phpmailer, $wp_theme_directories;

require_once $wpLoad;
