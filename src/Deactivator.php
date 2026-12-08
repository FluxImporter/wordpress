<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Multisite\SiteLifecycle;

final class Deactivator
{
    /**
     * @param bool $networkWide Whether the plugin is being deactivated on the whole network.
     */
    public static function deactivate(bool $networkWide = false): void
    {
        flush_rewrite_rules();
        // Every tick, the recurring one and the single ones that continue work (slice 4, spec C19). On network
        // deactivation, every site's that has one, with no time budget (`SiteLifecycle::unscheduleNetwork()`).
        if ($networkWide && is_multisite()) {
            SiteLifecycle::unscheduleNetwork(get_current_network_id());
            return;
        }
        wp_unschedule_hook(Schedules\Scheduler::HOOK);
    }
}
