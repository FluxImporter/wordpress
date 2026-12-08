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

// A multisite install picks its site from the request's host and path, and dies when no site matches. The suite has no
// request, so it is the main site's: the network's domain from wp-config.php (`npm run test:wp:multisite`).
if (! isset($_SERVER['HTTP_HOST'])) {
    $config = (string) file_get_contents(dirname($wpLoad) . '/wp-config.php');
    if (1 === preg_match('/define\(\s*[\'"]DOMAIN_CURRENT_SITE[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $config, $m)) {
        $_SERVER['HTTP_HOST'] = $m[1];
        $_SERVER['REQUEST_URI'] = '/';
        // Read by core when it logs a new site (`wpmu_log_new_registrations`).
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }
}

// PHPUnit includes this file inside a method, so the globals WordPress sets at file scope must be declared here.
global $wpdb, $current_site, $current_blog, $wp_rewrite, $shortcode_tags, $wp, $phpmailer, $wp_theme_directories;

require_once $wpLoad;

// WordPress 6.6 stores autoload as 'on', 'off', 'auto' and so on; 6.5 knows only 'yes' and 'no'. When wp-env switches an
// install a newer WordPress wrote down to 6.5, no row says 'yes', and 6.5's wp_load_alloptions() then falls back to
// caching every option: a lock held at that moment, or an option deleted later, stays in the request's cache. That was
// the "first run after switching to 6.5" MigrationTest failure (Task 24). Give 6.5 the values it reads, as a
// downgrade would need; a fresh 6.5 install (CI) already has them.
if (! function_exists('wp_autoload_values_to_autoload')) {
    $wpdb->query("UPDATE {$wpdb->options} SET autoload = 'yes' WHERE autoload IN ('on', 'auto', 'auto-on')");
    $wpdb->query("UPDATE {$wpdb->options} SET autoload = 'no' WHERE autoload IN ('off', 'auto-off')");
    wp_cache_flush();
}
