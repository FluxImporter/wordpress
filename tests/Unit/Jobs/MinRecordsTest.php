<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\MinRecords;
use PHPUnit\Framework\TestCase;

/**
 * `minRecords` (EmDash Task 30, `engine/batch.ts` `countPass` and `engine/jobs.ts` `checkMinRecords`): a job below it
 * fails with `TOO_FEW_RECORDS` and EmDash's message; the option is a whole number from 1 to 1,000,000.
 */
final class MinRecordsTest extends TestCase
{
    public function test_check_below_at_and_above_minimum(): void
    {
        self::assertSame(
            ['code' => 'TOO_FEW_RECORDS', 'message' => 'The source has 3 records; this import needs at least 50'],
            MinRecords::check(3, 50),
        );
        self::assertNull(MinRecords::check(50, 50), 'at the minimum the run goes on');
        self::assertNull(MinRecords::check(51, 50));
        self::assertNull(MinRecords::check(0, null), 'no minimum, no count');
        self::assertSame(
            'The source has 1 record; this import needs at least 1,000,000',
            MinRecords::check(1, 1000000)['message'] ?? null,
        );
        self::assertSame(
            'The source has 0 records; this import needs at least 1',
            MinRecords::check(0, 1)['message'] ?? null,
        );
        self::assertSame(
            'The source has 12,345 records; this import needs at least 20,000',
            MinRecords::check(12345, 20000)['message'] ?? null,
        );
        self::assertSame('TOO_FEW_RECORDS', MinRecords::CODE);
        self::assertSame(1000000, MinRecords::MAX);
    }

    public function test_min_records_out_of_range_refused(): void
    {
        foreach ([1, 50, 1000000, 7.0] as $valid) {
            self::assertNull(MinRecords::problem($valid), var_export($valid, true));
        }
        foreach ([0, -1, 1000001, 2.5, '50', true, [], null] as $invalid) {
            self::assertSame(
                'minRecords must be a whole number from 1 to 1,000,000',
                MinRecords::problem($invalid),
                var_export($invalid, true),
            );
        }
        self::assertSame(7, MinRecords::of(7.0));
        self::assertNull(MinRecords::of(null));
        self::assertNull(MinRecords::of('7'), 'a stored value that isn\'t a number is no minimum');
    }
}
