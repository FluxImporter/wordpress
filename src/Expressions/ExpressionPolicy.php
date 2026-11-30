<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

/**
 * What a template expression may use, mirroring `checkTemplate` and `compileExpression` in EmDash's
 * `packages/emdash/src/engine/expressions.ts`, with its problem texts. It walks every node of the
 * parsed expression, so a reference counts wherever it sits: a lambda body, a block, a predicate,
 * either side of `~>`. Text inside a string literal is not a reference.
 *
 * @phpstan-type Found array{
 *   regex: bool, transform: bool, group: bool, binding: bool, wildcard: bool,
 *   nondeterministic: array<string, true>, unavailable: array<string, true>, uncalled: array<string, true>
 * }
 */
final class ExpressionPolicy
{
    /** The key `markContextReads` sets on a node that calls a built-in on its context value. */
    public const READS_CONTEXT = 'flux_reads_context';

    /** Functions that give a different result on every call. */
    public const NONDETERMINISTIC_FUNCTIONS = ['now', 'millis', 'random', 'shuffle'];

    /**
     * The JSONata built-ins a template may call: each one's work is about linear in its arguments
     * and result, which the step count charges. EmDash's `ALLOWED_FUNCTIONS`.
     */
    public const ALLOWED_FUNCTIONS = [
        // Strings.
        'string', 'substring', 'substringBefore', 'substringAfter', 'lowercase', 'uppercase', 'length', 'trim',
        'pad', 'contains', 'replace', 'split', 'join', 'encodeUrlComponent', 'encodeUrl', 'decodeUrlComponent',
        'decodeUrl',
        // Numbers.
        'number', 'floor', 'ceil', 'round', 'abs', 'sqrt', 'power', 'formatBase', 'sum', 'max', 'min', 'average',
        // Booleans and types.
        'boolean', 'not', 'exists', 'type',
        // Arrays, objects and functions.
        'count', 'map', 'filter', 'single', 'reduce', 'append', 'reverse', 'lookup', 'keys',
        // Dates.
        'toMillis', 'fromMillis',
    ];

    /**
     * Every other built-in JSONata 2.2.2 defines. A `$` name in no list is the template's own
     * variable.
     */
    public const UNAVAILABLE_FUNCTIONS = [
        'match', 'formatNumber', 'formatInteger', 'parseInteger', 'eval', 'sort', 'distinct', 'clone', 'spread',
        'merge', 'each', 'sift', 'zip', 'error', 'assert', 'base64encode', 'base64decode',
    ];

    /**
     * The allowed built-ins that take the context value when an argument is left out, with how
     * many arguments they need (EmDash's `CONTEXT_ARGUMENTS`).
     */
    public const CONTEXT_ARGUMENTS = [
        'string' => 1, 'substring' => 2, 'substringBefore' => 2, 'substringAfter' => 2, 'lowercase' => 1,
        'uppercase' => 1, 'length' => 1, 'trim' => 1, 'pad' => 2, 'contains' => 2, 'replace' => 3, 'split' => 2,
        'encodeUrlComponent' => 1, 'encodeUrl' => 1, 'decodeUrlComponent' => 1, 'decodeUrl' => 1, 'number' => 1,
        'floor' => 1, 'ceil' => 1, 'round' => 1, 'abs' => 1, 'sqrt' => 1, 'power' => 2, 'formatBase' => 1,
        'boolean' => 1, 'not' => 1, 'keys' => 1, 'lookup' => 2, 'toMillis' => 1, 'fromMillis' => 1,
    ];

    /**
     * The first reason the parsed expression is not allowed in a template, or null. In order:
     * a regular expression; any reference to `$now`, `$millis`, `$random` or `$shuffle`; any
     * reference to a built-in outside ALLOWED_FUNCTIONS; the transform operator; grouping a
     * sequence (`expr{...}`); the `@` and `#` bindings; the wildcards `*` and `**`; an allowed
     * built-in that is not called directly (passed as a value, partially applied, bound to a
     * variable or used as a parameter name).
     *
     * @param array<string, mixed> $ast From the engine's `parse`.
     */
    public function check(array $ast): ?string
    {
        $found = [
            'regex' => false,
            'transform' => false,
            'group' => false,
            'binding' => false,
            'wildcard' => false,
            'nondeterministic' => [],
            'unavailable' => [],
            'uncalled' => [],
        ];
        $this->walk($ast, $found, false);

        if ($found['regex']) {
            return 'Regular expressions are not supported in templates';
        }
        if ([] !== $found['nondeterministic']) {
            return self::names($found['nondeterministic'])
                . ' cannot be used: expressions must give the same result on every run';
        }
        if ([] !== $found['unavailable']) {
            $verb = 1 === count($found['unavailable']) ? 'is' : 'are';

            return self::names($found['unavailable']) . " {$verb} not available in templates";
        }
        if ($found['transform']) {
            return 'The transform operator |...| is not supported in templates';
        }
        if ($found['group']) {
            return 'Grouping a sequence (expr{…}) is not supported in templates; an object constructor on its own'
                . ' ({…}) is';
        }
        if ($found['binding']) {
            return 'The focus and index bindings @$x and #$i are not supported in templates';
        }
        if ($found['wildcard']) {
            return 'The wildcards * and ** are not supported in templates; name the fields';
        }
        if ([] !== $found['uncalled']) {
            return self::names($found['uncalled']) . ' can only be called directly in templates: built-in functions'
                . ' cannot be passed as values, bound to variables or partially applied';
        }

        return null;
    }

    /**
     * The same tree with READS_CONTEXT set on each node that calls an allowed built-in on its
     * context value (`$length()` inside a lambda reads the whole record, which no node built), so
     * evaluation can charge it for that value: a call with fewer arguments than the built-in
     * needs, or a `~>` whose right side is one even with the left side as its first argument.
     *
     * @param array<string, mixed> $ast
     * @return array<string, mixed>
     */
    public function markContextReads(array $ast): array
    {
        $type = $ast['type'] ?? null;

        if ('call' === $type && self::readsContext($ast, 0)) {
            $ast[self::READS_CONTEXT] = true;
        }
        if (
            'binary' === $type && '~>' === ($ast['operator'] ?? null) && is_array($ast['right'] ?? null)
            && 'call' === ($ast['right']['type'] ?? null) && self::readsContext($ast['right'], 1)
        ) {
            $ast[self::READS_CONTEXT] = true;
        }

        foreach ($ast as $key => $child) {
            if (is_array($child)) {
                $ast[$key] = $this->markContextReadsIn($child);
            }
        }

        return $ast;
    }

    /**
     * @param array<int|string, mixed> $value A node or a list of nodes.
     * @return array<int|string, mixed>
     */
    private function markContextReadsIn(array $value): array
    {
        if (isset($value['type']) && is_string($value['type'])) {
            // A node: its keys are names.
            $node = [];
            foreach ($value as $key => $child) {
                if (is_string($key)) {
                    $node[$key] = $child;
                }
            }

            return $this->markContextReads($node);
        }

        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = $this->markContextReadsIn($child);
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $call
     */
    private static function readsContext(array $call, int $extra): bool
    {
        $name = self::calledName($call);
        $needs = null === $name ? null : (self::CONTEXT_ARGUMENTS[$name] ?? null);
        $arguments = $call['arguments'] ?? null;

        return null !== $needs && is_array($arguments) && count($arguments) + $extra < $needs;
    }

    /**
     * The built-in a call node calls by name (`$length(...)` gives `length`), or null.
     *
     * @param array<string, mixed> $call
     */
    private static function calledName(array $call): ?string
    {
        $callee = $call['callee'] ?? null;

        if (! is_array($callee) || 'variable' !== ($callee['type'] ?? null) || ! is_string($callee['name'] ?? null)) {
            return null;
        }

        return substr($callee['name'], 1);
    }

    /**
     * Records what the node and everything under it uses. $called is true when the node is the
     * callee of a call.
     *
     * @param array<int|string, mixed> $node
     * @param Found                    $found
     */
    private function walk(array $node, array &$found, bool $called): void
    {
        $type = $node['type'] ?? null;

        if (! is_string($type)) {
            foreach ($node as $child) {
                if (is_array($child)) {
                    $this->walk($child, $found, false);
                }
            }

            return;
        }

        switch ($type) {
            case 'literal':
                // A regular expression literal: the lexer gives its pattern and flags.
                if (is_array($node['value'] ?? null)) {
                    $found['regex'] = true;
                }

                return;
            case 'variable':
                $this->reference($found, (string) ($node['name'] ?? ''), $called);

                return;
            case 'function':
                foreach ((array) ($node['parameters'] ?? []) as $parameter) {
                    $this->reference($found, (string) $parameter, false);
                }
                break;
            case 'transform':
                $found['transform'] = true;
                break;
            case 'group':
                $found['group'] = true;
                break;
            case 'bind':
                $found['binding'] = true;
                break;
            case 'wildcard':
            case 'wildcard_context':
            case 'descendant':
            case 'descendant_context':
                $found['wildcard'] = true;
                break;
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $this->walk($child, $found, 'call' === $type && 'callee' === $key);
            }
        }
    }

    /**
     * @param Found $found
     */
    private function reference(array &$found, string $variable, bool $called): void
    {
        $name = substr($variable, 1);

        if (in_array($name, self::NONDETERMINISTIC_FUNCTIONS, true)) {
            $found['nondeterministic'][$name] = true;
        } elseif (in_array($name, self::ALLOWED_FUNCTIONS, true)) {
            if (! $called) {
                $found['uncalled'][$name] = true;
            }
        } elseif (in_array($name, self::UNAVAILABLE_FUNCTIONS, true)) {
            $found['unavailable'][$name] = true;
        }
    }

    /**
     * "$a, $b" for the names found, sorted as JavaScript sorts strings.
     *
     * @param array<string, true> $found
     */
    private static function names(array $found): string
    {
        $names = array_keys($found);
        sort($names, SORT_STRING);

        return implode(', ', array_map(static fn (string $name): string => '$' . $name, $names));
    }
}
