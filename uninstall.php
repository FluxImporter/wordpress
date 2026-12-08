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
// ran on are skipped after a check of their options and tables (WordPress Task 32).
if (is_multisite()) {
    \FluxImporter\Multisite\SiteLifecycle::eachSite(static function (): void {
        if (\FluxImporter\Multisite\SiteLifecycle::hasData()) {
            \FluxImporter\Multisite\SiteLifecycle::removeSiteData();
        }
    }, null, null);
} else {
    \FluxImporter\Multisite\SiteLifecycle::removeSiteData();
}

// Users are shared by every site of a network: the rollback's sign-in mark goes once.
delete_metadata('user', 0, \FluxImporter\Jobs\Revert::SIGNED_IN, '', true);
