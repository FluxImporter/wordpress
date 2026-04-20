<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\RecordFilter;
use PHPUnit\Framework\TestCase;

final class RecordFilterTest extends TestCase
{
    private RecordFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new RecordFilter();
    }

    public function test_empty_filters_returns_all_records(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        self::assertSame($records, $this->filter->apply($records, []));
    }

    public function test_equals_matches_exact_value(): void
    {
        $records = [['status' => 'published'], ['status' => 'draft']];
        $out = $this->filter->apply($records, [['field' => 'status', 'operator' => 'equals', 'value' => 'published']]);
        self::assertCount(1, $out);
        self::assertSame('published', $out[0]['status']);
    }

    public function test_not_equals_excludes_matches(): void
    {
        $records = [['status' => 'published'], ['status' => 'draft']];
        $out = $this->filter->apply($records, [['field' => 'status', 'operator' => 'not_equals', 'value' => 'draft']]);
        self::assertCount(1, $out);
        self::assertSame('published', $out[0]['status']);
    }

    public function test_contains_substring_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'contains', 'value' => 'lph']]);
        self::assertCount(1, $out);
    }

    public function test_not_contains_excludes_substring(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'not_contains', 'value' => 'lph']]);
        self::assertCount(1, $out);
        self::assertSame('Bravo', $out[0]['name']);
    }

    public function test_starts_with_prefix_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'starts_with', 'value' => 'Al']]);
        self::assertCount(1, $out);
        self::assertSame('Alpha', $out[0]['name']);
    }

    public function test_ends_with_suffix_match(): void
    {
        $records = [['name' => 'Alpha'], ['name' => 'Bravo']];
        $out = $this->filter->apply($records, [['field' => 'name', 'operator' => 'ends_with', 'value' => 'vo']]);
        self::assertCount(1, $out);
        self::assertSame('Bravo', $out[0]['name']);
    }

    public function test_greater_than_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'greater_than', 'value' => 10]]);
        self::assertCount(1, $out);
        self::assertSame(15, $out[0]['n']);
    }

    public function test_less_than_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'less_than', 'value' => 10]]);
        self::assertCount(1, $out);
    }

    public function test_greater_or_equal_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'greater_or_equal', 'value' => 10]]);
        self::assertCount(2, $out);
    }

    public function test_less_or_equal_numeric(): void
    {
        $records = [['n' => 5], ['n' => 10], ['n' => 15]];
        $out = $this->filter->apply($records, [['field' => 'n', 'operator' => 'less_or_equal', 'value' => 10]]);
        self::assertCount(2, $out);
    }

    public function test_is_empty_matches_null_and_empty_string(): void
    {
        $records = [['x' => null], ['x' => ''], ['x' => 'ok']];
        $out = $this->filter->apply($records, [['field' => 'x', 'operator' => 'is_empty']]);
        self::assertCount(2, $out);
    }

    public function test_is_not_empty_excludes_empty(): void
    {
        $records = [['x' => null], ['x' => 'ok']];
        $out = $this->filter->apply($records, [['field' => 'x', 'operator' => 'is_not_empty']]);
        self::assertCount(1, $out);
        self::assertSame('ok', $out[0]['x']);
    }

    public function test_in_list_casts_values_to_string(): void
    {
        $records = [['id' => 1], ['id' => 2], ['id' => 3]];
        $out = $this->filter->apply($records, [['field' => 'id', 'operator' => 'in_list', 'value' => ['1', '3']]]);
        self::assertCount(2, $out);
    }

    public function test_not_in_list_excludes_matches(): void
    {
        $records = [['id' => 1], ['id' => 2], ['id' => 3]];
        $out = $this->filter->apply($records, [['field' => 'id', 'operator' => 'not_in_list', 'value' => ['2']]]);
        self::assertCount(2, $out);
    }

    public function test_regex_matches_pattern(): void
    {
        $records = [['code' => 'A-123'], ['code' => 'B-456'], ['code' => 'none']];
        $out = $this->filter->apply($records, [['field' => 'code', 'operator' => 'regex', 'value' => '/^[A-Z]-\d+$/']]);
        self::assertCount(2, $out);
    }

    public function test_and_logic_requires_all_rules(): void
    {
        $records = [
            ['status' => 'pub', 'n' => 5],
            ['status' => 'pub', 'n' => 15],
            ['status' => 'draft', 'n' => 15],
        ];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
                ['field' => 'n', 'operator' => 'greater_than', 'value' => 10],
            ],
            'AND'
        );
        self::assertCount(1, $out);
        self::assertSame(15, $out[0]['n']);
    }

    public function test_or_logic_requires_any_rule(): void
    {
        $records = [
            ['status' => 'pub', 'n' => 5],
            ['status' => 'draft', 'n' => 15],
            ['status' => 'draft', 'n' => 5],
        ];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
                ['field' => 'n', 'operator' => 'greater_than', 'value' => 10],
            ],
            'OR'
        );
        self::assertCount(2, $out);
    }

    public function test_dot_path_reads_nested_values(): void
    {
        $records = [
            ['meta' => ['author' => ['name' => 'Ada']]],
            ['meta' => ['author' => ['name' => 'Bob']]],
        ];
        $out = $this->filter->apply($records, [['field' => 'meta.author.name', 'operator' => 'equals', 'value' => 'Ada']]);
        self::assertCount(1, $out);
    }

    public function test_dot_path_reads_numeric_index(): void
    {
        $records = [
            ['items' => [['sku' => 'A1'], ['sku' => 'A2']]],
            ['items' => [['sku' => 'B1'], ['sku' => 'B2']]],
        ];
        $out = $this->filter->apply($records, [['field' => 'items.0.sku', 'operator' => 'equals', 'value' => 'A1']]);
        self::assertCount(1, $out);
    }

    public function test_missing_field_is_treated_as_empty(): void
    {
        $records = [['a' => 1], ['b' => 2]];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'is_empty']]);
        self::assertCount(1, $out);
        self::assertSame(2, $out[0]['b']);
    }

    public function test_unknown_operator_is_dropped(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'contians', 'value' => 1]]);
        self::assertCount(2, $out);
    }

    public function test_invalid_regex_pattern_is_dropped(): void
    {
        $records = [['a' => 'x'], ['a' => 'y']];
        $out = $this->filter->apply($records, [['field' => 'a', 'operator' => 'regex', 'value' => '/[/']]);
        self::assertCount(2, $out);
    }

    public function test_unknown_logic_defaults_to_and(): void
    {
        $records = [['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3]];
        $out = $this->filter->apply(
            $records,
            [
                ['field' => 'a', 'operator' => 'equals', 'value' => 1],
                ['field' => 'b', 'operator' => 'equals', 'value' => 2],
            ],
            'WHATEVER'
        );
        self::assertCount(1, $out);
    }
}
