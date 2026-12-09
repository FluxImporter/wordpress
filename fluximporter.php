<?php

declare(strict_types=1);

/**
 * Plugin Name:       Flux Importer
 * Plugin URI:        https://www.fluximporter.com/wordpress/
 * Description:       Import data from APIs, files and more into WordPress posts, users and terms.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Flux Importer
 * Author URI:        https://www.fluximporter.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       flux-importer
 * Domain Path:       /languages
 */

if (! defined('ABSPATH')) {
    exit;
}

define('FLUX_IMPORTER_VERSION', '1.0.0');
define('FLUX_IMPORTER_DB_VERSION', 19);
define('FLUX_IMPORTER_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('FLUX_IMPORTER_PLUGIN_URL', plugin_dir_url(__FILE__));
define('FLUX_IMPORTER_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('FLUX_IMPORTER_TEXT_DOMAIN', 'flux-importer');
define('FLUX_IMPORTER_BUILD_DIR', FLUX_IMPORTER_PLUGIN_DIR . 'build/');
define('FLUX_IMPORTER_BUILD_URL', FLUX_IMPORTER_PLUGIN_URL . 'build/');

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
    // league/commonmark and its dependencies, scoped into FluxImporter\Vendor\ by Strauss (composer.json "extra"),
    // so another plugin's copies of them can't collide with ours.
    if (file_exists(__DIR__ . '/vendor-prefixed/autoload.php')) {
        require_once __DIR__ . '/vendor-prefixed/autoload.php';
    }
} else {
    require_once __DIR__ . '/includes/class-autoloader.php';
}

register_activation_hook(__FILE__, static function (bool $networkWide = false): void {
    \FluxImporter\Activator::activate(
        \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Storage\Database\Migrator::class),
        $networkWide,
    );
});

register_deactivation_hook(__FILE__, static function (bool $networkWide = false): void {
    \FluxImporter\Deactivator::deactivate($networkWide);
});

\FluxImporter\Plugin::getInstance()->boot();
