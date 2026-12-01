<?php

declare(strict_types=1);

namespace FluxImporter;

final class Deactivator
{
    public static function deactivate(): void
    {
        flush_rewrite_rules();
        // Every tick, the recurring one and the single ones that continue work (slice 4, spec C19).
        wp_unschedule_hook(Schedules\Scheduler::HOOK);
    }
}
