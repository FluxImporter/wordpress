<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// No container here, so load the autoloader the way fluximporter.php does: SettingsStore
// owns which keys under the shared option belong to this plugin, and this file must not
// guess at that a second time.
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    require_once __DIR__ . '/includes/class-autoloader.php';
}

/** @var \wpdb $wpdb */
global $wpdb;

$tables = [
    $wpdb->prefix . 'fluximporter_importers',
    $wpdb->prefix . 'fluximporter_logs',
    $wpdb->prefix . 'fluximporter_files',
];

foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS `{$table}`"); // phpcs:ignore WordPress.DB
}

delete_option('flux_importer_db_version');

// flux_importer_settings is shared with the predecessor plugin, which keeps its own ai
// section — API key included — under it. Deleting the option would take that with us, so
// remove the declared keys and leave whatever else is stored there.
(new \FluxImporter\Settings\SettingsStore(new \FluxImporter\Settings\SettingsSchema()))->reset();
