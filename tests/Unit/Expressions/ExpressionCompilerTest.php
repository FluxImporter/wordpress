<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\ExpressionLimits;
use PHPUnit\Framework\TestCase;

final class ExpressionCompilerTest extends TestCase
{
    public function test_compiles_a_valid_expression(): void
    {
        self::assertInstanceOf(CompiledExpression::class, (new ExpressionCompiler())->compile('$lowercase(name)'));
    }

    public function test_a_syntax_error_names_the_code_and_character(): void
    {
        $problem = (new ExpressionCompiler())->compile('price >');

        self::assertIsString($problem);
        self::assertMatchesRegularExpression('/^JSONata S0207 at character \d+: \S/', $problem);
    }

    public function test_refuses_an_expression_over_the_byte_limit(): void
    {
        $expr = "'" . str_repeat('é', 2048) . "'";

        self::assertSame(
            'The expression is 4098 bytes; expressions are limited to 4096',
            (new ExpressionCompiler())->compile($expr)
        );
    }

    public function test_allows_an_expression_at_the_byte_limit(): void
    {
        $expr = "'" . str_repeat('a', ExpressionLimits::MAX_BYTES - 2) . "'";

        self::assertInstanceOf(CompiledExpression::class, (new ExpressionCompiler())->compile($expr));
    }

    public function test_refuses_what_the_policy_refuses(): void
    {
        self::assertSame('$sort is not available in templates', (new ExpressionCompiler())->compile('$sort(a)'));
    }
}
