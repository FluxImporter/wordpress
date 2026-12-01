<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * Turns the rewrite's filter rules into one `source.filter` expression (template-format.md §7): the expression gives
 * `RecordFilter`'s result, PHP 8 semantics included, except for the §7.3 differences, which are warned on per rule.
 * A `regex` rule or an expression over 4,096 bytes converts nothing: the rules are kept and the user rewrites them.
 */
final class FilterMigration
{
    public const MAX_EXPRESSION_BYTES = 4096;

    private const COMPARISONS = [
        'greater_than' => '>',
        'less_than' => '<',
        'greater_or_equal' => '>=',
        'less_or_equal' => '<=',
    ];

    private const OPERATORS = [
        'equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with', 'greater_than', 'less_than',
        'greater_or_equal', 'less_or_equal', 'is_empty', 'is_not_empty', 'in_list', 'not_in_list', 'regex',
    ];

    private const RESERVED = ['and', 'or', 'in', 'true', 'false', 'null'];

    private const DIFFERENCES = [
        1 => 'Text made only of 0-9 . + - e E that is not a JSONata number ("+5", ".5", "5.") fails the record '
            . 'with filter_error, where PHP compared it as a number',
        2 => 'Text padded with a vertical tab or form feed compares as text, where PHP read it as a number',
        3 => 'Arrays read differently: PHP read "Array" and nothing through an array, the expression reads JSON text '
            . 'and maps over the items',
        4 => 'Floats with more than 14 significant digits, or from 1e15 and below 1e-4, are written as JSONata '
            . 'writes them, not as PHP did',
        5 => 'Text compares by UTF-16 code units, where PHP compared bytes: characters above U+FFFF order '
            . 'differently against U+E000 to U+FFFF',
    ];

    /**
     * @param list<mixed> $rules      The rewrite's `filters`: `{field, operator, value}` rules.
     * @param string      $logic      `filter_logic`: "OR", or anything else for "AND".
     * @param bool        $jsonSource Whether the importer read JSON (`api`, or a `file` of `file_type` json).
     */
    public static function convert(array $rules, string $logic, bool $jsonSource): FilterConversion
    {
        $parts = [];
        $warnings = [];
        $notes = [];
        foreach ($rules as $index => $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $operator = (string) ($rule['operator'] ?? '');
            if ('regex' === $operator) {
                return new FilterConversion(null, true, [], [
                    'The filter has a regex rule, and templates have no regular expressions: rewrite the filter as a '
                    . 'source.filter expression. The old rules are kept in the migration notes.',
                ]);
            }
            if (! in_array($operator, self::OPERATORS, true)) {
                continue;
            }
            $field = (string) ($rule['field'] ?? '');
            $value = $rule['value'] ?? null;
            if ('' === $field) {
                $parts[] = self::bool(self::php($operator, null, $value));
                continue;
            }
            $path = self::path($field);
            if (null === $path) {
                $notes[] = sprintf(
                    'Filter rule %d (field "%s") was dropped: a field name with a backtick or an empty segment '
                    . 'can\'t be written in an expression',
                    $index + 1,
                    $field,
                );
                continue;
            }
            $parts[] = self::expression($operator, $path, $value);
            foreach (self::differences($operator, $field, $value, $jsonSource) as $difference) {
                $warnings[] = [
                    'rule' => (int) $index,
                    'difference' => $difference,
                    'message' => sprintf(
                        'Filter rule %d (%s %s): %s',
                        $index + 1,
                        $field,
                        $operator,
                        self::DIFFERENCES[$difference],
                    ),
                ];
            }
        }
        if ([] === $parts) {
            return new FilterConversion(null, false, $warnings, $notes);
        }
        $joiner = 'OR' === strtoupper($logic) ? ' or ' : ' and ';
        $filter = implode($joiner, array_map(static fn (string $p): string => '(' . $p . ')', $parts));
        if (strlen($filter) > self::MAX_EXPRESSION_BYTES) {
            return new FilterConversion(null, true, [], [sprintf(
                'The filter converts to an expression of %s bytes, over the template limit of 4,096 bytes: rewrite '
                . 'it as a shorter source.filter expression. The old rules are kept in the migration notes.',
                number_format(strlen($filter)),
            )]);
        }

        return new FilterConversion($filter, false, $warnings, $notes);
    }

    /**
     * The rule's field as an expression path (§7.1), or null when a segment can't be written.
     */
    public static function path(string $field): ?string
    {
        $out = '';
        foreach (explode('.', $field) as $i => $segment) {
            if ('' === $segment || str_contains($segment, '`')) {
                return null;
            }
            if ($i > 0 && 1 === preg_match('/^[0-9]+$/D', $segment)) {
                $out .= '[' . $segment . ']';
                continue;
            }
            $plain = 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment)
                && ! in_array($segment, self::RESERVED, true);
            $out .= ($i > 0 ? '.' : '') . ($plain ? $segment : '`' . $segment . '`');
        }

        return $out;
    }

    private static function expression(string $operator, string $p, mixed $value): string
    {
        $s = sprintf('($type(%1$s) = "null" ? "" : $type(%1$s) = "boolean" ? (%1$s ? "1" : "") : %1$s & "")', $p);
        $v = self::literal($value);

        return match ($operator) {
            'equals' => $s . ' = ' . $v,
            'not_equals' => $s . ' != ' . $v,
            'contains' => sprintf('$contains(%s, %s)', $s, $v),
            'not_contains' => sprintf('$not($contains(%s, %s))', $s, $v),
            'starts_with' => sprintf('$substring(%1$s, 0, $length(%2$s)) = %2$s', $s, $v),
            'ends_with' => sprintf('$substring(%1$s, $length(%1$s) - $length(%2$s)) = %2$s', $s, $v),
            'is_empty' => sprintf('$not($exists(%1$s) and $boolean(%1$s)) or %1$s = "0"', $p),
            'is_not_empty' => sprintf('$exists(%1$s) and $boolean(%1$s) and %1$s != "0"', $p),
            'in_list' => is_array($value) ? sprintf('%s in %s', $s, self::list($value)) : 'false',
            'not_in_list' => is_array($value) ? sprintf('$not(%s in %s)', $s, self::list($value)) : 'true',
            default => self::comparison($operator, $p, $value),
        };
    }

    private static function comparison(string $operator, string $p, mixed $value): string
    {
        $op = self::COMPARISONS[$operator];
        $constants = sprintf(
            '$type(%1$s) = "boolean" ? (%1$s ? %2$s : %3$s) : $type(%1$s) in ["array", "object"] ? %4$s : %5$s',
            $p,
            self::bool(self::php($operator, true, $value)),
            self::bool(self::php($operator, false, $value)),
            self::bool(self::php($operator, ['x'], $value)),
            self::bool(self::php($operator, null, $value)),
        );
        $v = self::literal($value);
        if (! self::numeric($value)) {
            return sprintf(
                '$type(%1$s) = "number" or $type(%1$s) = "string" ? (%1$s & "") %2$s %3$s : %4$s',
                $p,
                $op,
                $v,
                $constants,
            );
        }
        $trimmed = trim((string) $value);
        $number = 1 === preg_match('/^[+-]?[0-9]{1,18}$/D', $trimmed) ? (int) $trimmed : (float) $trimmed;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs outside WordPress in tests
        $n = json_encode($number, JSON_PRESERVE_ZERO_FRACTION);

        return sprintf(
            '$type(%1$s) = "number" ? %1$s %2$s %3$s : $type(%1$s) = "string" ? ($trim(%1$s) != "" and '
            . '$count($filter($split($trim(%1$s), ""), function($c) { $not($contains("0123456789.+-eE", $c)) })) = 0 '
            . '? $number($trim(%1$s)) %2$s %3$s : %1$s %2$s %4$s) : %5$s',
            $p,
            $op,
            $n,
            $v,
            $constants,
        );
    }

    /**
     * The §7.3 differences that can affect the rule.
     *
     * @return list<int>
     */
    private static function differences(string $operator, string $field, mixed $value, bool $jsonSource): array
    {
        $comparison = isset(self::COMPARISONS[$operator]);
        $emptiness = 'is_empty' === $operator || 'is_not_empty' === $operator;
        $differences = [];
        if ($comparison && self::numeric($value)) {
            $differences[] = 1;
            $differences[] = 2;
        }
        // A path through an array, an array read as text (S), or an array of empty items for empty().
        if (str_contains($field, '.') || ! $comparison) {
            $differences[] = 3;
        }
        if ($jsonSource && ! $comparison && ! $emptiness) {
            $differences[] = 4;
        }
        if ($comparison && ! self::numeric($value)) {
            $differences[] = 5;
        }

        return $differences;
    }

    private static function numeric(mixed $value): bool
    {
        return (is_string($value) || is_int($value) || is_float($value)) && is_numeric($value);
    }

    private static function literal(mixed $value): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs outside WordPress in tests
        return (string) json_encode(self::text($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<mixed> $values
     */
    private static function list(array $values): string
    {
        return '[' . implode(', ', array_map([self::class, 'literal'], array_values($values))) . ']';
    }

    /**
     * PHP's `(string)`, as RecordFilter applies it.
     */
    private static function text(mixed $value): string
    {
        if (is_array($value)) {
            return 'Array';
        }
        if (is_object($value)) {
            return '';
        }

        return (string) $value;
    }

    private static function bool(bool $b): string
    {
        return $b ? 'true' : 'false';
    }

    /**
     * RecordFilter's result for record value `$a` (the PHP constants of §7.1 and empty fields).
     */
    private static function php(string $operator, mixed $a, mixed $b): bool
    {
        $text = static fn (mixed $x): string => self::text($x);
        $inList = static function () use ($a, $b, $text): bool {
            if (! is_array($b)) {
                return false;
            }
            foreach ($b as $item) {
                if ($text($item) === $text($a)) {
                    return true;
                }
            }
            return false;
        };

        return match ($operator) {
            'equals' => $text($a) === $text($b),
            'not_equals' => $text($a) !== $text($b),
            'contains' => str_contains($text($a), $text($b)),
            'not_contains' => ! str_contains($text($a), $text($b)),
            'starts_with' => str_starts_with($text($a), $text($b)),
            'ends_with' => str_ends_with($text($a), $text($b)),
            'greater_than' => ($a <=> $b) > 0,
            'less_than' => ($a <=> $b) < 0,
            'greater_or_equal' => ($a <=> $b) >= 0,
            'less_or_equal' => ($a <=> $b) <= 0,
            'is_empty' => empty($a),
            'is_not_empty' => ! empty($a),
            'in_list' => $inList(),
            'not_in_list' => ! $inList(),
            default => false,
        };
    }
}
