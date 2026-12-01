<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\Evaluation;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\ExpressionLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runaway expressions end as `Evaluation(ok: false, limit: true)`, stopped by a step count or a
 * check made before anything large is built: PHP cannot catch running out of memory, so the
 * limits must fire first. The wall-clock bound is 2 s locally; CI machines may be slower, so
 * FLUX_EXPRESSION_LIMIT_SECONDS raises it there.
 */
final class ExpressionLimitsTest extends TestCase
{
    private function compile(string $expr): CompiledExpression
    {
        $compiled = (new ExpressionCompiler())->compile($expr);
        self::assertInstanceOf(CompiledExpression::class, $compiled, is_string($compiled) ? $compiled : '');

        return $compiled;
    }

    private static function secondsAllowed(): float
    {
        $env = getenv('FLUX_EXPRESSION_LIMIT_SECONDS');

        return false === $env || '' === $env ? 2.0 : (float) $env;
    }

    public function test_limits_match_emdash(): void
    {
        self::assertSame(4096, ExpressionLimits::MAX_BYTES);
        self::assertSame(100000, ExpressionLimits::STEPS);
        self::assertSame(1000, ExpressionLimits::TIMEOUT_MS);
        self::assertSame(200, ExpressionLimits::DEPTH);
        self::assertSame(100000, ExpressionLimits::SEQUENCE);
        self::assertSame(10000, ExpressionLimits::PAD_MAX_WIDTH);
        self::assertSame(32, ExpressionLimits::ARRAY_MAX_DEPTH);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function runaways(): array
    {
        return [
            'range of 5 million' => [
                '$count([1..5000000])',
                '/^JSONata D2015: The maximum sequence length of 100000 was exceeded/',
            ],
            '$pad to 100 million' => [
                "\$pad('a', 100000000)",
                '/^\$pad width is limited to 10000 characters$/',
            ],
            '3000 x 3000 nested $map' => [
                '$count($map([1..3000], function($a) { $map([1..3000], function($b) { $a * $b }) }))',
                '/^Expression exceeded 100000 evaluation steps$/',
            ],
        ];
    }

    #[DataProvider('runaways')]
    public function test_runaway_ends_as_a_limit(string $expr, string $message): void
    {
        $compiled = $this->compile($expr);
        $started = hrtime(true);
        $result = $compiled->evaluate([]);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertFalse($result->ok);
        self::assertMatchesRegularExpression($message, $result->message);
        self::assertLessThan(self::secondsAllowed(), $seconds);
        // EmDash refuses `$pad` with a plain error, so `limit` is false there; the others are limits.
        $expectLimit = ! str_contains($expr, '$pad');
        self::assertSame($expectLimit, $result->limit);
    }

    public function test_steps_stop_a_loop_before_its_strings_grow_large(): void
    {
        $result = $this->compile(
            "\$reduce([1..20000], function(\$acc, \$v) { \$acc & '" . str_repeat('x', 200) . "' }, '')"
        )->evaluate([]);

        self::assertEquals(new Evaluation(false, null, false, true, 'Expression exceeded 100000 evaluation steps'), $result);
    }

    public function test_join_is_checked_before_it_builds(): void
    {
        // Reading 50,000 words is within the steps; joining them with a 10,000-character separator
        // would build 500 million characters, which the check refuses before building.
        $result = $this->compile("\$join(words, \$pad('', 10000, '-'))")
            ->evaluate(['words' => array_fill(0, 50000, 'abcdefghij')]);

        self::assertFalse($result->ok);
        self::assertTrue($result->limit);
        self::assertSame('Expression exceeded 100000 evaluation steps', $result->message);
    }

    public function test_deep_recursion_is_a_limit(): void
    {
        $result = $this->compile('($f := function($n) { $n > 0 ? 1 + $f($n - 1) : 0 }; $f(100000))')->evaluate([]);

        self::assertFalse($result->ok);
        self::assertTrue($result->limit);
    }

    public function test_time_limit_is_a_limit(): void
    {
        $compiled = (new ExpressionCompiler(timeoutMs: 1))->compile(
            '$count($map([1..300], function($a) { $map([1..300], function($b) { $a * $b }) }))'
        );
        self::assertInstanceOf(CompiledExpression::class, $compiled);

        $result = $compiled->evaluate([]);

        self::assertFalse($result->ok);
        self::assertTrue($result->limit);
        self::assertStringStartsWith('JSONata D1012', $result->message);
    }

    public function test_a_record_nesting_arrays_past_the_limit_fails_every_expression(): void
    {
        $record = ['a' => 1];
        $deep = 1;
        for ($i = 0; $i < ExpressionLimits::ARRAY_MAX_DEPTH + 1; $i++) {
            $deep = [$deep];
        }
        $record['deep'] = $deep;

        self::assertEquals(
            new Evaluation(false, null, false, true, 'The record nests arrays more than 32 levels deep'),
            $this->compile('a')->evaluate($record)
        );
    }

    public function test_a_record_nesting_arrays_to_the_limit_is_read(): void
    {
        $deep = 1;
        for ($i = 0; $i < ExpressionLimits::ARRAY_MAX_DEPTH; $i++) {
            $deep = ['k' => [$deep]];
        }

        self::assertEquals(new Evaluation(true, 1), $this->compile('a')->evaluate(['a' => 1, 'deep' => $deep]));
    }

    public function test_pad_width_at_the_limit_is_allowed(): void
    {
        $result = $this->compile("\$length(\$pad('a', -10000, '😀é'))")->evaluate([]);

        self::assertEquals(new Evaluation(true, 10000), $result);
    }

    public function test_string_with_indentation_is_refused(): void
    {
        self::assertEquals(
            new Evaluation(false, null, false, false, '$string with indentation is not available in templates'),
            $this->compile('$string(o, true)')->evaluate(['o' => ['a' => 1]])
        );
    }

    public function test_from_millis_pictures_are_capped(): void
    {
        self::assertSame(
            '$fromMillis pictures are limited to 256 characters',
            $this->compile('$fromMillis(0, p)')->evaluate(['p' => str_repeat('[Y]', 100)])->message
        );
        self::assertSame(
            '$fromMillis widths are limited to 64',
            $this->compile("\$fromMillis(0, '[Y,100000000]')")->evaluate([])->message
        );
        self::assertEquals(new Evaluation(true, '1970'), $this->compile("\$fromMillis(0, '[Y,4]')")->evaluate([]));
    }

    /**
     * A lone surrogate is not UTF-8, so a `/u` pattern can't read the picture; the width is still
     * found and capped (EmDash: the same message).
     */
    public function test_from_millis_width_cap_holds_with_a_lone_surrogate(): void
    {
        foreach (["'[Y\\ud800,100000000]'", "'[Y\\ud800,300000000]'", "'[\\udc00 Y , 1000000]'"] as $picture) {
            self::assertEquals(
                new Evaluation(false, null, false, false, '$fromMillis widths are limited to 64'),
                $this->compile("\$fromMillis(0, {$picture})")->evaluate([]),
                $picture
            );
        }
    }

    public function test_pad_with_a_missing_width_is_refused_as_on_emdash(): void
    {
        self::assertEquals(
            new Evaluation(false, null, false, false, '$pad width is limited to 10000 characters'),
            $this->compile("\$pad('a', nope, '-')")->evaluate([])
        );
    }

    public function test_string_with_indentation_is_refused_even_for_a_missing_value(): void
    {
        self::assertEquals(
            new Evaluation(false, null, false, false, '$string with indentation is not available in templates'),
            $this->compile('$string(nope, true)')->evaluate([])
        );
    }

    public function test_tail_recursion_stops_where_emdash_stops(): void
    {
        // A tail call costs the same steps on both platforms: EmDash runs 8,332 iterations of this
        // loop within 100,000 steps and stops on the next.
        $loop = '($f := function($n) { $n > 0 ? $f($n - 1) : 0 }; $f(%d))';

        self::assertEquals(new Evaluation(true, 0), $this->compile(sprintf($loop, 8332))->evaluate([]));
        self::assertEquals(
            new Evaluation(false, null, false, true, 'Expression exceeded 100000 evaluation steps'),
            $this->compile(sprintf($loop, 8333))->evaluate([])
        );
    }

    /**
     * Running out of memory is a fatal error no evaluation can turn into a failure, so these run in
     * a separate process with shared hosting's smaller memory limits.
     *
     * @return array<string, array{string}>
     */
    public static function runawayTailLoops(): array
    {
        return [
            'calls itself'          => ['($f := function($n) { $f($n) }; $f(1))'],
            'in a block'            => ['($f := function($n) { ($f($n)) }; $f(1))'],
            'in a condition'        => ['($f := function($n) { $n ? $f($n) : 0 }; $f(1))'],
            'without arguments'     => ['($f := function() { $f() }; $f())'],
            'counting down forever' => ['($f := function($n) { $n > 0 ? $f($n - 1) : 0 }; $f(1000000))'],
        ];
    }

    #[DataProvider('runawayTailLoops')]
    public function test_a_runaway_tail_loop_ends_as_a_limit_under_64_mb(string $expr): void
    {
        $script = sprintf(
            'require %s; $before = memory_get_usage(); $r = (new %s())->compile($argv[1])->evaluate([]);'
            . ' echo json_encode([$r->limit, $r->message, intdiv(memory_get_peak_usage() - $before, 1048576)]);',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            ExpressionCompiler::class,
        );
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=64M -r ' . escapeshellarg($script) . ' ' . escapeshellarg($expr) . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        [$limit, $message, $megabytes] = json_decode(implode("\n", $output), true);
        self::assertTrue($limit);
        self::assertSame('Expression exceeded 100000 evaluation steps', $message);
        self::assertLessThan(8, $megabytes);
    }

    /**
     * JavaScript's `\s` includes non-ASCII spaces, so EmDash reads past them to the width.
     */
    public function test_from_millis_width_cap_reads_past_unicode_spaces(): void
    {
        foreach (["'[Y,\\u00a0100000000]'", "'[Y,\\u3000100]'", "'[Y\\ud800,\\u00a0100]'"] as $picture) {
            self::assertEquals(
                new Evaluation(false, null, false, false, '$fromMillis widths are limited to 64'),
                $this->compile("\$fromMillis(0, {$picture})")->evaluate([]),
                $picture
            );
        }
    }

    /**
     * EmDash counts a picture's length in UTF-16 units, so a character outside the BMP counts twice.
     */
    public function test_from_millis_picture_length_is_counted_in_utf16_units(): void
    {
        self::assertEquals(
            new Evaluation(true, str_repeat('😀', 128)),
            $this->compile('$fromMillis(0, p)')->evaluate(['p' => str_repeat('😀', 128)])
        );
        self::assertEquals(
            new Evaluation(false, null, false, false, '$fromMillis pictures are limited to 256 characters'),
            $this->compile('$fromMillis(0, p)')->evaluate(['p' => str_repeat('😀', 129)])
        );
    }

    /**
     * A picture that isn't UTF-8 (raw bytes from a CSV): stray continuation bytes would count as
     * nothing, so every byte counts, which is at least what EmDash's decoder makes of them.
     */
    public function test_from_millis_picture_length_counts_bytes_that_are_not_utf8(): void
    {
        foreach ([str_repeat("\x80", 1000000), '[Y]' . str_repeat("\x80", 300), str_repeat("\xC3", 257)] as $picture) {
            self::assertEquals(
                new Evaluation(false, null, false, false, '$fromMillis pictures are limited to 256 characters'),
                $this->compile('$fromMillis(0, p)')->evaluate(['p' => $picture]),
                bin2hex(substr($picture, 0, 8))
            );
        }
    }

    /**
     * A lone surrogate (kept as three WTF-8 bytes) is one UTF-16 unit, as on EmDash.
     */
    public function test_from_millis_picture_length_counts_a_lone_surrogate_once(): void
    {
        $evaluation = $this->compile("\$fromMillis(0, '" . str_repeat('a', 255) . "\\ud800')")->evaluate([]);

        self::assertNotSame('$fromMillis pictures are limited to 256 characters', $evaluation->message);
    }
}
