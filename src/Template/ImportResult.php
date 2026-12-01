<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * A template imported from a file (spec T5): its id, whether it waits in the remap state, the problems (one per
 * re-map need, or the site check's), the job warnings, what the re-map step asks (null out of the remap state), and
 * the saved row.
 */
final class ImportResult
{
    /**
     * @param list<Problem>             $problems
     * @param list<string>              $warnings
     * @param array<string, mixed>|null $needs
     * @param array<string, mixed>      $row
     */
    public function __construct(
        public readonly string $id,
        public readonly bool $needsRemap,
        public readonly array $problems,
        public readonly array $warnings,
        public readonly ?array $needs,
        public readonly array $row
    ) {
    }
}
