<?php

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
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
delete_option('flux_importer_settings');
