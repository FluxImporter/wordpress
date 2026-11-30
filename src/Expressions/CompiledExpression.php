<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

use FluxImporter\Vendor\Jsonata\EvaluationException;
use FluxImporter\Vendor\Jsonata\EvaluationOptions;
use FluxImporter\Vendor\Jsonata\ExpressionService;
use stdClass;
use Throwable;

/**
 * A template expression that passed the policy, ready to evaluate against records (in
 * `JsonValue::decode` form). Made by `ExpressionCompiler`.
 */
final class CompiledExpression
{
    /** JSONata's codes for its depth, time and sequence limits, and the engine's runaway recursion. */
    private const LIMIT_CODES = ['D1011', 'D1012', 'D2015', 'U1001'];

    private readonly ExpressionService $engine;

    /**
     * @param array<string, mixed> $ast The parsed expression, with ExpressionPolicy's context marks.
     */
    public function __construct(
        private readonly array $ast,
        private readonly int $timeoutMs = ExpressionLimits::TIMEOUT_MS
    ) {
        $this->engine = new ExpressionService();
    }

    /**
     * Evaluates against one record. Never throws: a failure comes back as `ok: false`, with `limit`
     * when a step, time, depth or sequence limit stopped it.
     */
    public function evaluate(mixed $input): Evaluation
    {
        try {
            if (self::arrayDepth($input) > ExpressionLimits::ARRAY_MAX_DEPTH) {
                return new Evaluation(
                    false,
                    null,
                    false,
                    true,
                    sprintf('The record nests arrays more than %d levels deep', ExpressionLimits::ARRAY_MAX_DEPTH),
                );
            }

            $undefined = new stdClass();
            $options = new EvaluationOptions(
                timeoutMs: $this->timeoutMs,
                stack: ExpressionLimits::DEPTH,
                sequence: ExpressionLimits::SEQUENCE,
                hooks: new EvaluationGuard(ExpressionLimits::STEPS),
            );
            $value = $this->engine->evaluateParsed($this->ast, $input, [], $options, $undefined);

            return $value === $undefined ? new Evaluation(true, null, true) : new Evaluation(true, $value);
        } catch (ExpressionLimitReached $e) {
            return new Evaluation(false, null, false, true, $e->getMessage());
        } catch (EvaluationException $e) {
            $limit = in_array($e->jsonataCode, self::LIMIT_CODES, true);

            return new Evaluation(false, null, false, $limit, self::describe($e));
        } catch (Throwable $e) {
            return new Evaluation(false, null, false, false, $e->getMessage());
        }
    }

    /**
     * "JSONata S0207 at character 7: Unexpected end of expression", EmDash's wording for a
     * JSONata error.
     */
    public static function describe(EvaluationException $e): string
    {
        $message = (string) preg_replace('/^Error [A-Z]\d{4}: /', '', $e->getMessage());
        $at = $e->position > 0 ? " at character {$e->position}" : '';

        return "JSONata {$e->jsonataCode}{$at}: {$message}";
    }

    /**
     * The most arrays on any path from the value down to a leaf, without recursion. Lists are
     * arrays; other PHP arrays and objects are JSON objects.
     */
    private static function arrayDepth(mixed $value): int
    {
        $deepest = 0;
        $stack = [[$value, 0]];

        while ([] !== $stack) {
            [$node, $above] = array_pop($stack);
            if ($node instanceof stdClass) {
                $node = get_object_vars($node);
            }
            if (! is_array($node)) {
                continue;
            }
            $depth = array_is_list($node) ? $above + 1 : $above;
            $deepest = max($deepest, $depth);
            if ($deepest > ExpressionLimits::ARRAY_MAX_DEPTH) {
                return $deepest;
            }
            foreach ($node as $member) {
                if (is_array($member) || $member instanceof stdClass) {
                    $stack[] = [$member, $depth];
                }
            }
        }

        return $deepest;
    }
}
