<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Expressions\CompiledExpression;
use FluxImporter\Expressions\ExpressionCompiler;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\FilterMigration;
use PHPUnit\Framework\TestCase;

/**
 * template-format.md §7: the rewrite's filter rules become one `source.filter` expression that gives
 * `RecordFilter`'s result, except where §7.3 says it can't, and the migration warns on each rule such a difference
 * can affect.
 */
final class FilterMigrationTest extends TestCase
{
    /** The 38 kinds of value of §7: missing, null, blank, padded, numeric and other text, numbers, booleans, arrays. */
    private const VALUES = [
        'missing', 'null', '""', '" "', '"0"', '"5"', '" 5"', '"5 "', '"10"', '"9"', '"abc"', '"N/A"', '"0x1A"',
        '"+5"', '".5"', '"5."', '"1-2"', '"e"', '"5\u000b"', '"published"', '"Published"', '"pub"', '"draft"',
        '"1e1"', '"-3"', '"ünïcödé"', '0', '5', '10', '1.5', '-3', 'true', 'false', '[]', '{}', '["a"]', '["", 0]',
        '{"a": 1}',
    ];

    /**
     * Thirty rules over the 14 operators that have an expression (`regex` has none, D1).
     *
     * @return list<array{field: string, operator: string, value: mixed}>
     */
    private static function rules(): array
    {
        $rule = static fn (string $op, mixed $value, string $field = 'v'): array =>
            ['field' => $field, 'operator' => $op, 'value' => $value];

        return [
            $rule('equals', 'published'),
            $rule('equals', '5'),
            $rule('equals', ''),
            $rule('not_equals', 'draft'),
            $rule('not_equals', ''),
            $rule('contains', 'pub'),
            $rule('contains', ''),
            $rule('not_contains', 'a'),
            $rule('starts_with', 'pu'),
            $rule('starts_with', ''),
            $rule('ends_with', 'ed'),
            $rule('ends_with', '5'),
            $rule('greater_than', '5'),
            $rule('greater_than', 'abc'),
            $rule('less_than', '10'),
            $rule('less_than', 'm'),
            $rule('greater_or_equal', '0'),
            $rule('greater_or_equal', '1.5'),
            $rule('less_or_equal', '-3'),
            $rule('less_or_equal', 'N/A'),
            $rule('is_empty', ''),
            $rule('is_not_empty', ''),
            $rule('in_list', ['published', 'draft', '5']),
            $rule('in_list', 'not a list'),
            $rule('not_in_list', ['', '0']),
            $rule('not_in_list', 'x'),
            $rule('equals', 'x', ''),
            $rule('greater_than', 5, 'item.v'),
            $rule('contains', 'a', 'item.v'),
            $rule('is_empty', '', 'item.v'),
        ];
    }

    public function test_matches_record_filter(): void
    {
        $rules = self::rules();
        self::assertCount(30, $rules);
        self::assertCount(14, array_unique(array_column($rules, 'operator')));
        self::assertCount(38, self::VALUES);

        $compiler = new ExpressionCompiler();
        $recordFilter = new RecordFilter();
        $same = 0;
        $differences = [];
        foreach ($rules as $index => $rule) {
            $conversion = FilterMigration::convert([$rule], 'AND', false);
            self::assertFalse($conversion->rewriteNeeded);
            self::assertNotNull($conversion->filter);
            $expression = $compiler->compile($conversion->filter);
            self::assertInstanceOf(CompiledExpression::class, $expression, (string) $conversion->filter);
            $warned = [];
            foreach ($conversion->warnings as $warning) {
                $warned[$warning['difference']] = true;
            }

            foreach (self::VALUES as $value) {
                $json = self::record($rule['field'], $value);
                $php = [] !== self::silently(static fn () => $recordFilter->apply(
                    [json_decode($json, true)],
                    [$rule],
                ));
                $evaluation = $expression->evaluate(JsonValue::decode($json));
                $expr = $evaluation->ok ? (true === $evaluation->value) : null;
                if ($expr === $php) {
                    ++$same;
                    continue;
                }
                $item = self::difference($rule, $value, $evaluation->ok);
                self::assertNotNull(
                    $item,
                    sprintf('Rule %d %s on %s: RecordFilter %s, expression %s', $index, JsonValue::encode($rule), $value, var_export($php, true), $evaluation->ok ? var_export($evaluation->value, true) : 'error ' . $evaluation->message),
                );
                self::assertArrayHasKey($item, $warned, sprintf('Rule %d on %s differs as §7.3 item %d, unwarned', $index, $value, $item));
                $differences[] = $item;
            }
        }

        self::assertSame(1140, $same + count($differences));
        self::assertGreaterThan(1000, $same);
    }

    public function test_combines_rules_with_logic(): void
    {
        $rules = [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'published'],
            ['field' => 'price.amount', 'operator' => 'less_than', 'value' => '10'],
            ['field' => 'tags', 'operator' => 'is_not_empty', 'value' => ''],
        ];

        $and = FilterMigration::convert($rules, 'AND', true);
        $or = FilterMigration::convert($rules, 'or', true);

        self::assertSame(
            '(($type(status) = "null" ? "" : $type(status) = "boolean" ? (status ? "1" : "") : status & "") = "published")'
            . ' and ($type(price.amount) = "number" ? price.amount < 10 : $type(price.amount) = "string" ? ($trim(price.amount) != "" and $count($filter($split($trim(price.amount), ""), function($c) { $not($contains("0123456789.+-eE", $c)) })) = 0 ? $number($trim(price.amount)) < 10 : price.amount < "10") : $type(price.amount) = "boolean" ? (price.amount ? false : true) : $type(price.amount) in ["array", "object"] ? false : true)'
            . ' and ($exists(tags) and $boolean(tags) and tags != "0")',
            $and->filter,
        );
        self::assertStringContainsString(') or (', (string) $or->filter);
        self::assertNull(FilterMigration::convert([['field' => 'a', 'operator' => 'nope', 'value' => 1]], 'AND', false)->filter);
    }

    public function test_regex_keeps_rules_and_needs_rewrite(): void
    {
        $conversion = FilterMigration::convert([
            ['field' => 'status', 'operator' => 'equals', 'value' => 'published'],
            ['field' => 'sku', 'operator' => 'regex', 'value' => '/^A-/'],
        ], 'AND', false);

        self::assertNull($conversion->filter);
        self::assertTrue($conversion->rewriteNeeded);
        self::assertStringContainsString('regex', implode(' ', $conversion->notes));
    }

    public function test_over_4096_bytes_needs_rewrite(): void
    {
        $rules = [];
        for ($i = 0; $i < 20; ++$i) {
            $rules[] = ['field' => 'field_' . $i, 'operator' => 'greater_than', 'value' => (string) $i];
        }

        $conversion = FilterMigration::convert($rules, 'AND', false);

        self::assertNull($conversion->filter);
        self::assertTrue($conversion->rewriteNeeded);
        self::assertStringContainsString('4,096 bytes', implode(' ', $conversion->notes));
    }

    public function test_writes_paths_as_section_7_1_does(): void
    {
        self::assertSame('items[0].name', FilterMigration::path('items.0.name'));
        self::assertSame('`unit price`.`and`', FilterMigration::path('unit price.and'));
        self::assertSame('`0`.a', FilterMigration::path('0.a'));
        self::assertNull(FilterMigration::path('a`b'));
    }

    /**
     * The §7.3 item a difference belongs to, or null when none of items 1-3 explains it.
     *
     * @param array{field: string, operator: string, value: mixed} $rule
     */
    private static function difference(array $rule, string $value, bool $evaluated): ?int
    {
        $comparison = in_array(
            $rule['operator'],
            ['greater_than', 'less_than', 'greater_or_equal', 'less_or_equal'],
            true,
        );
        $numeric = is_numeric((string) $rule['value']);
        /** @var mixed $decoded */
        $decoded = 'missing' === $value ? null : json_decode($value, true);
        if ($comparison && $numeric && is_string($decoded)) {
            if (str_contains($decoded, "\v") || str_contains($decoded, "\f")) {
                return 2;
            }
            $trimmed = trim($decoded);
            if (! $evaluated && '' !== $trimmed && 1 === preg_match('/^[0-9.+\-eE]+$/', $trimmed)) {
                return 1;
            }
        }
        $nested = str_contains($rule['field'], '.');
        if ($nested || is_array($decoded)) {
            return 3;
        }

        return null;
    }

    private static function record(string $field, string $value): string
    {
        $inner = 'missing' === $value ? '{}' : '{"v": ' . $value . '}';

        return str_contains($field, '.') ? '{"item": ' . $inner . '}' : $inner;
    }

    /**
     * Runs `$fn` with PHP's "Array to string conversion" warning silenced: RecordFilter casts arrays to text.
     *
     * @template T
     * @param  callable(): T $fn
     * @return T
     */
    private static function silently(callable $fn): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }
}
