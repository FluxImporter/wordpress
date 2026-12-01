<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\StepBudget;
use PHPUnit\Framework\TestCase;

/**
 * The step budget (spec S13, P5).
 */
final class StepBudgetTest extends TestCase
{
    public function test_twenty_seconds_without_a_lower_limit(): void
    {
        self::assertSame(20.0, StepBudget::seconds(0));
        self::assertSame(20.0, StepBudget::seconds(30));
        self::assertSame(20.0, StepBudget::seconds(300));
    }

    public function test_php_s_limit_less_eight_seconds_when_lower(): void
    {
        self::assertSame(12.0, StepBudget::seconds(20));
        self::assertSame(19.0, StepBudget::seconds(27));
    }

    public function test_never_under_five_seconds(): void
    {
        self::assertSame(5.0, StepBudget::seconds(10));
        self::assertSame(5.0, StepBudget::seconds(1));
    }

    public function test_reads_max_execution_time_by_default(): void
    {
        $before = (string) ini_get('max_execution_time');
        ini_set('max_execution_time', '15');
        try {
            self::assertSame(7.0, StepBudget::seconds());
        } finally {
            ini_set('max_execution_time', $before);
        }
    }
}
