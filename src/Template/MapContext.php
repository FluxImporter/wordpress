<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * What a job knows when it maps records: the site's timezone (for `tz: "site"`), its clock, the job option `publish`,
 * and which mapped taxonomies are hierarchical (EmDash's `Job.taxonomies` snapshot).
 */
final class MapContext
{
    /**
     * @param array<int|string, bool> $hierarchical Taxonomy name => whether it is hierarchical; absent is flat. A
     *                                            numeric name such as "2024" is an integer key.
     */
    public function __construct(
        public readonly string $timezone = 'UTC',
        public readonly int $nowMs = 0,
        public readonly bool $publish = true,
        public readonly array $hierarchical = []
    ) {
    }
}
