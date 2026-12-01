<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\ImportBudget;
use PHPUnit\Framework\TestCase;

final class ImportBudgetTest extends TestCase
{
    public function test_fresh_budget_is_not_exhausted(): void
    {
        $now = 1000.0;
        $budget = new ImportBudget(
            now: static function () use (&$now): float {
                return $now;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        self::assertFalse($budget->exhausted());
    }

    public function test_time_threshold_trips_after_max_execution_time(): void
    {
        $now = 1000.0;
        $budget = new ImportBudget(
            now: static function () use (&$now): float {
                return $now;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        $now += 26.0;
        self::assertTrue($budget->exhausted());
        self::assertSame('time', $budget->reason());
    }

    public function test_memory_threshold_trips_above_85_percent(): void
    {
        $mem = 0;
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static function () use (&$mem): int {
                return $mem;
            },
            memoryLimitBytes: 1000,
        );
        $budget->start();
        $mem = 900;
        self::assertTrue($budget->exhausted());
        self::assertSame('memory', $budget->reason());
    }

    public function test_negative_one_memory_limit_is_unbounded(): void
    {
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static fn (): int => PHP_INT_MAX,
            memoryLimitBytes: -1,
        );
        $budget->start();
        self::assertFalse($budget->exhausted());
    }

    public function test_reason_defaults_to_time_when_neither_tripped(): void
    {
        $budget = new ImportBudget(
            now: static fn (): float => 1000.0,
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $budget->start();
        self::assertSame('time', $budget->reason());
    }

    public function test_a_step_can_be_given_less_than_the_budget_and_the_next_gets_it_back(): void
    {
        $now = 1000.0;
        $budget = new ImportBudget(
            now: static function () use (&$now): float {
                return $now;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
            seconds: 20.0,
        );
        $budget->start(8.0);
        $now += 8.5;
        self::assertTrue($budget->exhausted(), 'a scheduled tick gave this step only the 8 s it had left');

        $budget->start();
        self::assertFalse($budget->exhausted());
        $now += 19.0;
        self::assertFalse($budget->exhausted(), 'the next step has the whole budget again');
    }
}
