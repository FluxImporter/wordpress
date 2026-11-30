<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\ExpressionPolicy;
use FluxImporter\Vendor\Jsonata\ExpressionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The refusals of EmDash's `compileExpression` (`packages/emdash/src/engine/expressions.ts`), with
 * its problem texts. The texts the shared cases pin are checked again by SharedCasesTest.
 */
final class ExpressionPolicyTest extends TestCase
{
    private const NOT_DETERMINISTIC = ' cannot be used: expressions must give the same result on every run';
    private const NOT_CALLED = ' can only be called directly in templates: built-in functions cannot be passed as'
        . ' values, bound to variables or partially applied';

    private function problem(string $expr): ?string
    {
        return (new ExpressionPolicy())->check((new ExpressionService())->parse($expr));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'regex literal' => ['/regex/', 'Regular expressions are not supported in templates'],
            'regex argument' => ["\$replace(sku, /B/, 'x')", 'Regular expressions are not supported in templates'],
            'regex in a lambda' => [
                '$map(a, function($v) { $contains($v, /x/) })',
                'Regular expressions are not supported in templates',
            ],
            '$now called' => ['$now()', '$now' . self::NOT_DETERMINISTIC],
            '$now bound' => ['($x := $now; $x())', '$now' . self::NOT_DETERMINISTIC],
            '$random passed' => ['$map(a, $random)', '$random' . self::NOT_DETERMINISTIC],
            '$shuffle' => ['$shuffle(a)', '$shuffle' . self::NOT_DETERMINISTIC],
            '$millis' => ['$millis()', '$millis' . self::NOT_DETERMINISTIC],
            'two nondeterministic' => ['$now() & $random()', '$now, $random' . self::NOT_DETERMINISTIC],
            '$sort' => ['$sort([3, 1, 2])', '$sort is not available in templates'],
            '$eval' => ["\$eval('1+1')", '$eval is not available in templates'],
            '$distinct' => ['$distinct([1, 1, 2])', '$distinct is not available in templates'],
            'two unavailable' => ['$merge($spread(a))', '$merge, $spread are not available in templates'],
            'transform' => ["a ~> |b|{'c': 1}|", 'The transform operator |...| is not supported in templates'],
            'grouping' => [
                'items{tag: n}',
                'Grouping a sequence (expr{…}) is not supported in templates; an object constructor on its own'
                    . ' ({…}) is',
            ],
            'focus binding' => [
                'items@$i.n',
                'The focus and index bindings @$x and #$i are not supported in templates',
            ],
            'index binding' => [
                'items#$i.n',
                'The focus and index bindings @$x and #$i are not supported in templates',
            ],
            'wildcard' => ['*', 'The wildcards * and ** are not supported in templates; name the fields'],
            'descendants' => ['**', 'The wildcards * and ** are not supported in templates; name the fields'],
            'wildcard step' => ['items.*', 'The wildcards * and ** are not supported in templates; name the fields'],
            'built-in passed to ~>' => ["'  x ' ~> \$trim ~> \$uppercase()", '$trim' . self::NOT_CALLED],
            'built-in passed to $map' => ['$map(a, $string)', '$string' . self::NOT_CALLED],
            'built-in bound' => ['($f := $uppercase; $f(a))', '$uppercase' . self::NOT_CALLED],
            'built-in partially applied' => ['$substring(?, 1)', '$substring' . self::NOT_CALLED],
            'built-in as a parameter name' => ['function($string) { 1 }', '$string' . self::NOT_CALLED],
            'two built-ins passed' => ['$map($map(a, $trim), $string)', '$string, $trim' . self::NOT_CALLED],
        ];
    }

    #[DataProvider('refusals')]
    public function test_refuses_with_emdash_wording(string $expr, string $problem): void
    {
        self::assertSame($problem, $this->problem($expr));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function allowed(): array
    {
        return [
            'text that looks like a call' => ["'\$now() and \$random()'"],
            'text that looks like a regex' => ["'/a+/'"],
            'field names like built-ins' => ['now & random'],
            'plain pattern' => ["\$replace(name, '(a+)+$', '-')"],
            'object constructor' => ['{"a": price, "b": {"c": 1}}'],
            'object constructor in a path' => ["items.{'n': n}"],
            'chained call' => ['s ~> $substring(7)'],
            'path step call' => ['words.$uppercase()'],
            'user lambda passed' => ['($double := function($v) { $v * 2 }; $map(xs, $double))'],
            'user lambda partially applied' => ["(\$f := function(\$a, \$b) { \$a & \$b }; \$map(words, \$f('-', ?)))"],
            'user variable' => ['($x := 1; $x + 1)'],
            'every allowed built-in called' => [
                "\$string(1) & \$substring('a', 0) & \$substringBefore('a', 'b') & \$substringAfter('a', 'b')"
                . " & \$lowercase('a') & \$uppercase('a') & \$length('a') & \$trim('a') & \$pad('a', 2)"
                . " & \$contains('a', 'a') & \$replace('a', 'a', 'b') & \$join(\$split('a', ','))"
                . " & \$encodeUrlComponent('a') & \$encodeUrl('a') & \$decodeUrlComponent('a') & \$decodeUrl('a')"
                . " & \$number('1') & \$floor(1) & \$ceil(1) & \$round(1) & \$abs(1) & \$sqrt(1) & \$power(1, 2)"
                . ' & $formatBase(1) & $sum([1]) & $max([1]) & $min([1]) & $average([1]) & $boolean(1)'
                . ' & $not(true) & $exists(a) & $type(a) & $count([1]) & $map([1], function($v) { $v })'
                . ' & $filter([1], function($v) { true }) & $single([1]) & $reduce([1, 2], function($a, $b) { $a })'
                . " & \$append([1], 2) & \$reverse([1]) & \$lookup({}, 'a') & \$keys({})"
                . " & \$toMillis('2024') & \$fromMillis(0)",
            ],
        ];
    }

    #[DataProvider('allowed')]
    public function test_allows(string $expr): void
    {
        self::assertNull($this->problem($expr));
    }

    public function test_regex_is_reported_before_other_problems(): void
    {
        self::assertSame('Regular expressions are not supported in templates', $this->problem('$sort(*) & /a/'));
    }

    public function test_the_byte_limit_is_the_compilers_first_refusal(): void
    {
        $expr = '$now()' . str_repeat(' ', 4091);

        self::assertSame(
            'The expression is 4097 bytes; expressions are limited to 4096',
            (new ExpressionCompiler())->compile($expr)
        );
    }

    public function test_marks_built_in_calls_that_read_the_context(): void
    {
        $policy = new ExpressionPolicy();
        $ast = $policy->markContextReads((new ExpressionService())->parse('$map(a, function($v) { $length() & $length($v) })'));
        $marked = [];
        array_walk_recursive(
            $ast,
            static function (mixed $value, string|int $key) use (&$marked): void {
                if (ExpressionPolicy::READS_CONTEXT === $key) {
                    $marked[] = $value;
                }
            }
        );

        self::assertSame([true], $marked);
    }
}
