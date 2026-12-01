<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * What the filter migration made of an importer's rules (template-format.md §7): the `source.filter` expression, or
 * none, whether the user must rewrite the filter by hand, the §7.3 warnings per rule and notes for the user.
 */
final class FilterConversion
{
    /**
     * @param list<array{rule: int, difference: int, message: string}> $warnings
     * @param list<string>                                             $notes
     */
    public function __construct(
        public readonly ?string $filter,
        public readonly bool $rewriteNeeded,
        public readonly array $warnings,
        public readonly array $notes
    ) {
    }
}
