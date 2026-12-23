<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Schedules\RunVerdict;
use PHPUnit\Framework\TestCase;

/**
 * A scheduled run's outcome and the pause it causes (EmDash `schedules.ts` `runVerdict`, Task 31): `TOO_FEW_RECORDS`
 * is its own outcome and pause, unless the count read no record at all, which is an empty feed.
 */
final class RunVerdictTest extends TestCase
{
    public function test_too_few_records_is_its_own_pause_and_an_empty_count_is_an_empty_feed(): void
    {
        $tooFew = ['code' => 'TOO_FEW_RECORDS', 'message' => 'The source has 3 records; this import needs at least 50'];
        self::assertSame(
            ['outcome' => 'too_few_records', 'pause' => 'too_few_records'],
            RunVerdict::of(self::job('failed', ['error' => $tooFew, 'stats' => ['counted' => ['seq' => 3]]])),
        );
        self::assertSame(
            ['outcome' => 'empty_feed', 'pause' => 'empty_feed'],
            RunVerdict::of(self::job('failed', ['error' => $tooFew, 'stats' => ['counted' => ['seq' => 0]]])),
        );
        self::assertSame(
            ['outcome' => 'too_few_records', 'pause' => 'too_few_records'],
            RunVerdict::of(self::job('failed', ['error' => $tooFew, 'cursor' => ['offset' => 9, 'seq' => 2]])),
            'without a saved count, the cursor says what was read',
        );
        self::assertSame(
            ['outcome' => 'failed', 'pause' => 'job_failed'],
            RunVerdict::of(self::job('failed', ['error' => ['code' => 'csv_syntax', 'message' => 'x']])),
        );
    }

    public function test_a_refused_child_map_pauses_as_missing_refused(): void
    {
        $stats = ['childSlots' => 1024, 'childMissing' => ['stage' => 'done', 'refused' => ['sessions']]];
        self::assertSame(
            ['outcome' => 'missing_refused', 'pause' => 'missing_refused'],
            RunVerdict::of(self::job('completed', ['cursor' => ['offset' => 9, 'seq' => 2], 'stats' => $stats])),
        );
        $stats['childMissing']['refused'] = [];
        self::assertSame(
            ['outcome' => 'completed', 'pause' => null],
            RunVerdict::of(self::job('completed', ['cursor' => ['offset' => 9, 'seq' => 2], 'stats' => $stats])),
        );
    }

    public function test_completed_cancelled_empty_and_refused(): void
    {
        self::assertSame(
            ['outcome' => 'completed', 'pause' => null],
            RunVerdict::of(self::job('completed', ['cursor' => ['offset' => 9, 'seq' => 2]])),
        );
        self::assertSame(['outcome' => 'cancelled', 'pause' => 'cancelled'], RunVerdict::of(self::job('cancelled')));
        self::assertSame(['outcome' => 'empty_feed', 'pause' => 'empty_feed'], RunVerdict::of(self::job('completed')));
        self::assertSame(
            ['outcome' => 'missing_refused', 'pause' => 'missing_refused'],
            RunVerdict::of(self::job('completed', ['stats' => ['missing' => ['fromSeq' => 4, 'verdict' => 'refused']]])),
        );
        self::assertSame(
            ['outcome' => 'empty_feed', 'pause' => 'empty_feed'],
            RunVerdict::of(self::job('completed', [
                'cursor' => ['offset' => 0, 'seq' => 9],
                'stats' => ['missing' => ['fromSeq' => 0]],
            ])),
            'the first pass read nothing: the missing phase was skipped',
        );
        self::assertNull(RunVerdict::of(self::job('running')), 'an unfinished job has no verdict');
    }

    /**
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function job(string $status, array $patch = []): array
    {
        return $patch + ['status' => $status, 'error' => null, 'cursor' => ['offset' => 0, 'seq' => 0], 'stats' => []];
    }
}
