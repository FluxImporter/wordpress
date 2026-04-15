<?php

declare(strict_types=1);

namespace FluxImporter;

final class Deactivator
{
    public static function deactivate(): void
    {
        flush_rewrite_rules();
    }
}
