<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

final class ReconciliationResult
{
    public function __construct(
        public readonly int $removed,
        public readonly int $restored,
        /** @var list<string> */
        public readonly array $currentSet
    ) {
    }
}
