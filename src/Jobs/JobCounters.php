<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * EmDash's `Counters` (engine/types.ts, spec J3): every counter, 0 when absent. A rollback counts the entities it
 * reverted (`reverted`), kept (`conflict`, `locked`, `failed`) and found gone (`unchanged`). An import's missing phase
 * counts the posts it moved to the Trash or unpublished (`removed`, parity slice 8), and a job of a template with
 * children its children's (`CHILD_KEYS`, parity slice 15).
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
     * A job of a template with `children` counts its children apart from its records (template-format.md §13.3):
     * shared names, on both platforms. They are kept only on such a job, so other jobs' counters stay as they were.
     */
    public const CHILD_KEYS = ['childrenCreated', 'childrenUpdated', 'childrenRemoved'];

    /**
     * @param  array<string, mixed> $counters
     * @return array<string, int>
     */
    public static function of(array $counters, bool $children = false): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $out[$key] = (int) ($counters[$key] ?? 0);
        }
        $children = $children || [] !== array_intersect(self::CHILD_KEYS, array_keys($counters));
        foreach ($children ? self::CHILD_KEYS : [] as $key) {
            $out[$key] = (int) ($counters[$key] ?? 0);
        }

        return $out;
    }
}
