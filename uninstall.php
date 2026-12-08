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

// Everything the plugin keeps per site goes: SiteLifecycle::removeSiteData() names it all. On a network, the plugin
// may have run on any site of any network, network-wide or on its own, so every site is visited; the sites it never
// ran on are skipped after a check of their options and tables (WordPress Task 32). A network too large for one
// request is cleaned in passes: each goes on after the last site the one before cleaned, and WordPress keeps the
// plugin until a pass gets through, so deleting it again finishes the job. WP-CLI has no time limit.
if (is_multisite()) {
    wp_raise_memory_limit('admin');
    $fluxImporterCli = defined('WP_CLI') && WP_CLI;
    if ($fluxImporterCli && function_exists('set_time_limit')) {
        set_time_limit(0);
    }
    $fluxImporterBudget = $fluxImporterCli ? null : \FluxImporter\Importer\StepBudget::seconds();
    if (! \FluxImporter\Multisite\SiteLifecycle::uninstallNetwork($fluxImporterBudget)) {
        wp_die(
            esc_html__(
                'Flux Importer removed its data from part of the network before running out of time. Delete the plugin again to go on where it stopped.', // phpcs:ignore Generic.Files.LineLength.TooLong
                'flux-importer',
            ),
            esc_html__('Flux Importer', 'flux-importer'),
            ['response' => 503, 'back_link' => true],
        );
    }
} else {
    \FluxImporter\Multisite\SiteLifecycle::removeSiteData();
}

// Users are shared by every site of a network: the rollback's sign-in mark goes once.
delete_metadata('user', 0, \FluxImporter\Jobs\Revert::SIGNED_IN, '', true);
