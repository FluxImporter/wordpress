<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\Evaluation;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\JsonValue;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CompiledExpressionTest extends TestCase
{
    private function compile(string $expr): CompiledExpression
    {
        $compiled = (new ExpressionCompiler())->compile($expr);
        self::assertInstanceOf(CompiledExpression::class, $compiled, is_string($compiled) ? $compiled : '');

        return $compiled;
    }

    public function test_evaluates_against_a_record(): void
    {
        $result = $this->compile("first & ' ' & last")->evaluate(['first' => 'Ada', 'last' => 'Lovelace']);

        self::assertEquals(new Evaluation(true, 'Ada Lovelace'), $result);
    }

    public function test_reuses_one_compiled_expression(): void
    {
        $compiled = $this->compile('$number(price) * 2');

        self::assertSame(4, $compiled->evaluate(['price' => '2'])->value);
        self::assertSame(10, $compiled->evaluate(['price' => '5'])->value);
    }

    public function test_no_result_is_the_undefined_sentinel(): void
    {
        $result = $this->compile('nope')->evaluate(['a' => 1]);

        self::assertTrue($result->ok);
        self::assertTrue($result->undefined);
        self::assertNull($result->value);
    }

    public function test_null_is_a_value_not_undefined(): void
    {
        $result = $this->compile('a')->evaluate(['a' => null]);

        self::assertTrue($result->ok);
        self::assertFalse($result->undefined);
        self::assertNull($result->value);
    }

    public function test_a_failure_comes_back_with_the_jsonata_code(): void
    {
        $result = $this->compile('price > 0')->evaluate(['price' => '3']);

        self::assertFalse($result->ok);
        self::assertFalse($result->limit);
        self::assertStringStartsWith('JSONata T2009', $result->message);
    }

    public function test_never_throws_on_any_input(): void
    {
        $compiled = $this->compile('$string(a) & $count(b) & $substring(c, 1)');

        foreach ([null, 1, 'x', true, [], new stdClass(), ['a' => INF], ['b' => fopen('php://memory', 'r')]] as $input) {
            $result = $compiled->evaluate($input);
            self::assertInstanceOf(Evaluation::class, $result);
        }
    }

    public function test_never_throws_when_a_php_error_happens_inside(): void
    {
        // A resource is not JSON; whatever the engine makes of it, evaluate() must not throw.
        $result = $this->compile('$string(a)')->evaluate(['a' => fopen('php://memory', 'r')]);

        self::assertInstanceOf(Evaluation::class, $result);
    }

    public function test_a_php_warning_becomes_a_failure(): void
    {
        // A malformed tree (an identifier without a name) makes the engine read an absent key.
        $result = (new CompiledExpression(['type' => 'identifier']))->evaluate(['a' => 1]);

        self::assertFalse($result->ok);
        self::assertFalse($result->limit);
        self::assertStringContainsString('Undefined array key "name"', $result->message);
    }

    public function test_the_error_handler_is_restored(): void
    {
        $before = set_error_handler(null);
        restore_error_handler();

        (new CompiledExpression(['type' => 'identifier']))->evaluate([]);
        $this->compile('a')->evaluate(['a' => 1]);

        $after = set_error_handler(null);
        restore_error_handler();
        self::assertSame($before, $after);
    }

    public function test_missing_optional_arguments_count_as_left_out(): void
    {
        self::assertEquals(new Evaluation(true, 'bcdef'), $this->compile('$substring(s, 1, nope)')->evaluate(['s' => 'abcdef']));
        self::assertEquals(new Evaluation(true, 2), $this->compile('$round(n, nope)')->evaluate(['n' => 1.55]));
        self::assertEquals(new Evaluation(true, null, true), $this->compile("\$lookup(o, 'a')")->evaluate(['o' => ['b' => 1]]));
        self::assertEquals(new Evaluation(true, null, true), $this->compile("\$join(nope, ',')")->evaluate([]));
    }

    public function test_empty_object_results_stay_objects(): void
    {
        self::assertSame('{}', JsonValue::encode($this->compile('{}')->evaluate([])->value));
        self::assertSame('{}', JsonValue::encode($this->compile('e')->evaluate(JsonValue::decode('{"e":{}}'))->value));
        self::assertSame('[]', JsonValue::encode($this->compile('l')->evaluate(JsonValue::decode('{"l":[]}'))->value));
    }

    public function test_reads_records_in_json_value_form(): void
    {
        $record = JsonValue::decode('{"id":123456789012345678,"o":{}}');

        self::assertSame('123456789012345680', $this->compile('$string(id)')->evaluate($record)->value);
        self::assertSame('object', $this->compile('$type(o)')->evaluate($record)->value);
    }

    public function test_evaluation_defaults(): void
    {
        $evaluation = new Evaluation(true);

        self::assertNull($evaluation->value);
        self::assertFalse($evaluation->undefined);
        self::assertFalse($evaluation->limit);
        self::assertSame('', $evaluation->message);
    }
}
