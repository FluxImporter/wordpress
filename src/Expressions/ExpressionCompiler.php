<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

use FluxImporter\Vendor\Jsonata\EvaluationException;
use FluxImporter\Vendor\Jsonata\ExpressionService;
use Throwable;

/**
 * Parses a template expression once, as EmDash's `compileExpression` does. Fails, with EmDash's
 * problem text, for an expression over ExpressionLimits::MAX_BYTES, a syntax error (the message
 * names the JSONata code and character), or anything ExpressionPolicy refuses.
 */
final class ExpressionCompiler
{
    /**
     * @param int $timeoutMs For tests; templates always get ExpressionLimits::TIMEOUT_MS.
     */
    public function __construct(private readonly int $timeoutMs = ExpressionLimits::TIMEOUT_MS)
    {
    }

    /**
     * @return CompiledExpression|string The compiled expression, or the problem.
     */
    public function compile(string $expr): CompiledExpression|string
    {
        $bytes = strlen($expr);
        if ($bytes > ExpressionLimits::MAX_BYTES) {
            return sprintf(
                'The expression is %d bytes; expressions are limited to %d',
                $bytes,
                ExpressionLimits::MAX_BYTES,
            );
        }

        try {
            $ast = (new ExpressionService())->parse($expr);
        } catch (EvaluationException $e) {
            return CompiledExpression::describe($e);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        $policy = new ExpressionPolicy();
        $problem = $policy->check($ast);
        if (null !== $problem) {
            return $problem;
        }

        return new CompiledExpression($policy->markContextReads($ast), $this->timeoutMs);
    }
}
