<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * EmDash's `Counters` (engine/types.ts, spec J3): every counter, 0 when absent. A rollback counts the entities it
 * reverted (`reverted`), kept (`conflict`, `locked`, `failed`) and found gone (`unchanged`). An import's missing phase
 * counts the posts it moved to the Trash or unpublished (`removed`, parity slice 8).
 */
final class JobCounters
{
    public const KEYS = [
        'created',
        'updated',
        'unchanged',
        'locked',
        'conflict',
        'failed',
        'filtered',
        'reverted',
        'removed',
    ];

    /**
     * @param  array<string, mixed> $counters
     * @return array<string, int>
     */
    public static function of(array $counters): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $out[$key] = (int) ($counters[$key] ?? 0);
        }

        return $out;
    }
}
