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
    $wpdb->prefix . 'fluximporter_templates',
    $wpdb->prefix . 'fluximporter_sources',
    $wpdb->prefix . 'fluximporter_schedules',
    // Left by a site that never upgraded to database version 6.
    $wpdb->prefix . 'fluximporter_importers',
    $wpdb->prefix . 'fluximporter_logs',
    $wpdb->prefix . 'fluximporter_jobs',
    $wpdb->prefix . 'fluximporter_records',
    $wpdb->prefix . 'fluximporter_journal',
    // Version 16 (WordPress Task 27): the emails sent about scheduled runs.
    $wpdb->prefix . 'fluximporter_notifications',
    $wpdb->prefix . 'fluximporter_files',
];

foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS `{$table}`"); // phpcs:ignore WordPress.DB
}

delete_option('flux_importer_db_version');
delete_option(\FluxImporter\Security\CredentialStore::OPTION);
delete_option(\FluxImporter\Schedules\CronToken::OPTION);
// The schedules' locks, and every tick (parity slice 4).
$fluxImporterLocks = "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s";
$fluxImporterLike = $wpdb->esc_like(\FluxImporter\Schedules\Scheduler::lockName('')) . '%';
// @phpstan-ignore argument.type
$wpdb->query((string) $wpdb->prepare($fluxImporterLocks, $fluxImporterLike)); // phpcs:ignore WordPress.DB
wp_unschedule_hook(\FluxImporter\Schedules\Scheduler::HOOK);

// Fetched source files, and the parts of fetches that never finished.
$fluxImporterFiles = rtrim((string) wp_upload_dir()['basedir'], '/') . '/flux-importer';
$fluxImporterEmpty = static function (string $dir): void {
    if (is_dir($dir) && [] === array_diff(scandir($dir) ?: [], ['.', '..'])) {
        rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }
};
foreach (['staged', 'parts'] as $fluxImporterDir) {
    // scandir, not glob: its brace flag is undefined on some systems (musl, Solaris), and `*` alone skips .htaccess.
    $fluxImporterPath = $fluxImporterFiles . '/' . $fluxImporterDir;
    foreach (is_dir($fluxImporterPath) ? (scandir($fluxImporterPath) ?: []) : [] as $fluxImporterFile) {
        if (is_file($fluxImporterPath . '/' . $fluxImporterFile)) {
            wp_delete_file($fluxImporterPath . '/' . $fluxImporterFile);
        }
    }
    $fluxImporterEmpty($fluxImporterFiles . '/' . $fluxImporterDir);
}
$fluxImporterEmpty($fluxImporterFiles);

// flux_importer_settings is shared with the predecessor plugin. Every section this plugin
// declares is removed — the ai section included, whose key names it shares with the
// predecessor — and anything else stored under the option is left for whoever owns it.
(new \FluxImporter\Settings\SettingsStore(new \FluxImporter\Settings\SettingsSchema()))->reset();
