<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\EvaluationGuard;
use FluxImporter\Expressions\ExpressionLimitReached;
use FluxImporter\Expressions\ExpressionPolicy;
use FluxImporter\Vendor\Jsonata\EvaluationException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EvaluationGuardTest extends TestCase
{
    public function test_entering_a_node_is_one_step(): void
    {
        $guard = new EvaluationGuard(10);
        $guard->enter(['type' => 'literal'], []);
        $guard->enter(['type' => 'literal'], []);

        self::assertSame(2, $guard->steps());
    }

    public function test_a_result_costs_its_length_and_size(): void
    {
        $guard = new EvaluationGuard();
        $guard->leave(['type' => 'array'], [], range(1, 100));
        // 100 members, plus (8 + 100 x 16) bytes at 256 bytes a step.
        self::assertSame(107, $guard->steps());

        $guard = new EvaluationGuard();
        $guard->leave(['type' => 'binary'], [], str_repeat('x', 1000));
        self::assertSame(4, $guard->steps());

        $guard = new EvaluationGuard();
        $guard->leave(['type' => 'literal'], [], 5);
        self::assertSame(0, $guard->steps());
    }

    public function test_reading_the_context_is_charged_on_entry(): void
    {
        $guard = new EvaluationGuard();
        $guard->enter(['type' => 'call', ExpressionPolicy::READS_CONTEXT => true], str_repeat('x', 2560));
        self::assertSame(11, $guard->steps());

        $guard = new EvaluationGuard();
        $guard->enter(['type' => 'identifier', 'name' => 'a'], range(1, 10));
        self::assertSame(12, $guard->steps());
    }

    public function test_an_object_constructor_on_an_array_is_charged_as_grouping(): void
    {
        $guard = new EvaluationGuard();
        $guard->enter(['type' => 'object', 'pairs' => []], range(1, 1024));

        self::assertSame(1025, $guard->steps());
    }

    public function test_passing_the_limit_throws(): void
    {
        $guard = new EvaluationGuard(2);
        $guard->enter(['type' => 'literal'], []);
        $guard->enter(['type' => 'literal'], []);

        $this->expectException(ExpressionLimitReached::class);
        $this->expectExceptionMessage('Expression exceeded 2 evaluation steps');
        $guard->enter(['type' => 'literal'], []);
    }

    public function test_split_and_replace_are_checked_before_they_build(): void
    {
        $guard = new EvaluationGuard(100);
        self::assertSame(['a,b', ','], $guard->callBuiltin('split', ['a,b', ','], null));

        $this->expectException(ExpressionLimitReached::class);
        $guard->callBuiltin('replace', [str_repeat('a', 1000), 'a', str_repeat('b', 100)], null);
    }

    public function test_split_of_every_character_is_checked(): void
    {
        $this->expectException(ExpressionLimitReached::class);
        (new EvaluationGuard(100))->callBuiltin('split', [str_repeat('a', 200), ''], null);
    }

    public function test_patterns_must_be_text(): void
    {
        $this->expectException(EvaluationException::class);
        $this->expectExceptionMessage('Argument 2 of function "contains" does not match function signature');
        (new EvaluationGuard())->callBuiltin('contains', ['abc', static fn (): bool => true], null);
    }

    public function test_to_millis_with_a_picture_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('$toMillis with a picture is not available in templates');
        (new EvaluationGuard())->callBuiltin('toMillis', ['2024', '[Y]'], null);
    }

    public function test_a_missing_pad_width_is_refused(): void
    {
        // The engine leaves a missing argument out, keeping the others' positions.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('$pad width is limited to 10000 characters');
        (new EvaluationGuard())->callBuiltin('pad', [0 => 'a', 2 => '-'], null);
    }

    public function test_missing_patterns_and_separators_pass_to_the_engine(): void
    {
        $guard = new EvaluationGuard();

        self::assertSame([0 => 'a,b', 2 => 1], $guard->callBuiltin('split', [0 => 'a,b', 2 => 1], null));
        self::assertSame([0 => 'abc', 2 => 'x'], $guard->callBuiltin('replace', [0 => 'abc', 2 => 'x'], null));
        self::assertSame([0 => 'abc'], $guard->callBuiltin('contains', [0 => 'abc'], null));
    }

    public function test_a_picture_that_is_not_utf8_is_still_checked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('$fromMillis widths are limited to 64');
        (new EvaluationGuard())->callBuiltin('fromMillis', [0, "[Y\xED\xA0\x80 ,\t100]"], null);
    }

    public function test_other_built_ins_pass_unchanged(): void
    {
        self::assertSame(['abc'], (new EvaluationGuard())->callBuiltin('uppercase', ['abc'], null));
        self::assertSame(['a', 10000], (new EvaluationGuard())->callBuiltin('pad', ['a', 10000], null));
        self::assertSame(['2024'], (new EvaluationGuard())->callBuiltin('toMillis', ['2024'], null));
    }
}
