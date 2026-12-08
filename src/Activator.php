<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Multisite\SiteLifecycle;
use FluxImporter\Storage\Database\Migrator;

final class Activator
{
    /**
     * Installs the current site, or on network activation the network's sites as time allows (WordPress Task 32).
     *
     * @param Migrator $migrator    The schema of the plugin's tables.
     * @param bool     $networkWide Whether the plugin is being activated on the whole network.
     */
    public static function activate(Migrator $migrator, bool $networkWide = false): void
    {
        if (is_multisite()) {
            // An uninstall that stopped part way left its cursor; the next uninstall walks every site again, as sites
            // below the cursor may have data once more.
            delete_site_option(SiteLifecycle::UNINSTALL_CURSOR);
        }
        if ($networkWide && is_multisite()) {
            SiteLifecycle::forPlugin($migrator)->installNetwork();
            return;
        }
        $migrator->run();
        // The schedules' tick (parity slice 4); `init` puts it back if it goes missing.
        Plugin::scheduleTick();
    }
}
