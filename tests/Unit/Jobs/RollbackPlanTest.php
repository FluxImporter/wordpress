<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\RollbackPlan;
use PHPUnit\Framework\TestCase;

/**
 * A rollback's counts (spec R11; EmDash `planOf`): the four tiles of Rollback.dc.html from the job's `undo` split, kept
 * from conflict, failed and locked rows, and gone from unchanged ones.
 */
final class RollbackPlanTest extends TestCase
{
    public function test_reads_the_tiles_from_a_rollback_job(): void
    {
        $plan = RollbackPlan::ofJob([
            'counters' => [
                'created' => 0,
                'updated' => 0,
                'unchanged' => 2,
                'locked' => 1,
                'conflict' => 3,
                'failed' => 1,
                'filtered' => 0,
                'reverted' => 9,
            ],
            'stats' => ['undo' => ['deleted' => 4, 'restored' => 3, 'recovered' => 2]],
        ]);

        self::assertSame(
            ['toDelete' => 4, 'toRestore' => 3, 'toBringBack' => 2, 'kept' => 5, 'gone' => 2],
            $plan->toArray(),
        );
        self::assertSame(9, $plan->changes());
        self::assertSame(16, $plan->found());
    }

    public function test_a_job_with_no_rows_yet_counts_nothing(): void
    {
        $plan = RollbackPlan::ofJob(['counters' => [], 'stats' => []]);

        self::assertSame(
            ['toDelete' => 0, 'toRestore' => 0, 'toBringBack' => 0, 'kept' => 0, 'gone' => 0],
            $plan->toArray(),
        );
        self::assertSame(0, $plan->found());
    }
}
