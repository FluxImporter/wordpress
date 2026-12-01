<?php

declare(strict_types=1);

namespace FluxImporter;

use FluxImporter\Storage\Database\Migrator;

final class Activator
{
    public static function activate(Migrator $migrator): void
    {
        $migrator->run();
        // The schedules' tick (parity slice 4); `init` puts it back if it goes missing.
        Plugin::scheduleTick();
    }
}
