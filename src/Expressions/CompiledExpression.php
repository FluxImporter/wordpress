<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Expressions;

use ErrorException;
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
     * Whether the expression reads the variable `$parent`, which only a child map binds (template-format.md §13.1;
     * EmDash's `readsParent`): any variable node of that name, as EmDash looks for it.
     */
    public function readsParent(): bool
    {
        $stack = [$this->ast];
        while ([] !== $stack) {
            $node = array_pop($stack);
            if ('variable' === ($node['type'] ?? null) && '$parent' === ($node['name'] ?? null)) {
                return true;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
        }

        return false;
    }

    /**
     * Evaluates against one record. Never throws: a failure comes back as `ok: false`, with `limit`
     * when a step, time, depth or sequence limit stopped it. `$bindings` holds a child map's `$parent`
     * (`['parent' => <the parent record>]`, template-format.md §13.1).
     *
     * @param mixed                     $input    The record, as `JsonValue::decode` reads it.
     * @param array<string, mixed>|null $bindings The names bound for the expression, without their `$`.
     */
    public function evaluate(mixed $input, ?array $bindings = null): Evaluation
    {
        // A PHP warning or notice inside the engine fails this evaluation instead of reaching the
        // site's log; deprecations go on as usual.
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- turns engine warnings into a failed evaluation
        set_error_handler(
            // Whatever the site's error_reporting, so the outcome is the same everywhere (the
            // engine silences nothing with `@`).
            static function (int $severity, string $message, string $file, int $line): bool {
                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_USER_ERROR | E_RECOVERABLE_ERROR,
        );

        try {
            return $this->evaluateRecord($input, $bindings ?? []);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param mixed                $input    The record.
     * @param array<string, mixed> $bindings The names bound for the expression, without their `$`.
     */
    private function evaluateRecord(mixed $input, array $bindings): Evaluation
    {
        try {
            $deepest = self::arrayDepth($input);
            foreach ($bindings as $bound) {
                $deepest = max($deepest, self::arrayDepth($bound));
            }
            if ($deepest > ExpressionLimits::ARRAY_MAX_DEPTH) {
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
            $value = $this->engine->evaluateParsed($this->ast, $input, $bindings, $options, $undefined);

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
        $message = preg_replace('/^Error [A-Z]\d{4}: /', '', $e->getMessage()) ?? $e->getMessage();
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
