<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\MappingTransforms;
use PHPUnit\Framework\TestCase;

final class MappingTransformsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_trim_strips_whitespace(): void
    {
        self::assertSame('hello', (new MappingTransforms())->apply('trim', '  hello  '));
    }

    public function test_lowercase_changes_case(): void
    {
        self::assertSame('hello', (new MappingTransforms())->apply('lowercase', 'HELLO'));
    }

    public function test_uppercase_changes_case(): void
    {
        self::assertSame('HELLO', (new MappingTransforms())->apply('uppercase', 'hello'));
    }

    public function test_strip_tags_removes_html(): void
    {
        self::assertSame('hi', (new MappingTransforms())->apply('strip_tags', '<b>hi</b>'));
    }

    public function test_absint_returns_absolute_int(): void
    {
        self::assertSame(7, (new MappingTransforms())->apply('absint', '-7'));
    }

    public function test_intval_casts_to_int(): void
    {
        self::assertSame(42, (new MappingTransforms())->apply('intval', '42abc'));
    }

    public function test_to_bool_casts_to_bool(): void
    {
        self::assertTrue((new MappingTransforms())->apply('to_bool', '1'));
        self::assertFalse((new MappingTransforms())->apply('to_bool', ''));
    }

    public function test_unknown_transform_passes_value_through(): void
    {
        self::assertSame('x', (new MappingTransforms())->apply('does_not_exist', 'x'));
    }

    public function test_has_returns_true_for_built_ins(): void
    {
        self::assertTrue((new MappingTransforms())->has('trim'));
    }

    public function test_has_returns_false_for_unknown(): void
    {
        self::assertFalse((new MappingTransforms())->has('does_not_exist'));
    }

    public function test_filter_can_register_a_new_transform(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['reverse'] = static fn (mixed $v): mixed => is_string($v) ? strrev((string) $v) : $v;

            return $defaults;
        };
        $t = new MappingTransforms();
        self::assertTrue($t->has('reverse'));
        self::assertSame('cba', $t->apply('reverse', 'abc'));
    }

    public function test_filter_can_override_a_built_in(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/mapping_transforms'] = static function (array $defaults): array {
            $defaults['trim'] = static fn (mixed $v): mixed => '[' . (string) $v . ']';

            return $defaults;
        };
        self::assertSame('[abc]', (new MappingTransforms())->apply('trim', 'abc'));
    }

    public function test_per_name_transform_filter_fires_with_frozen_argument_order_for_known_name(): void
    {
        $captured = null;
        $record   = ['sku' => '  A-1  '];
        add_filter(
            'flux_importer/mapping/transform/trim',
            function (mixed $value, mixed $raw, array $record) use (&$captured): mixed {
                $captured = [$value, $raw, $record];

                return $value;
            },
            10,
            3,
        );

        $result = (new MappingTransforms())->apply('trim', '  A-1  ', $record);

        self::assertSame('A-1', $result);
        self::assertSame(['A-1', '  A-1  ', $record], $captured);
    }

    public function test_per_name_transform_filter_fires_for_unknown_name_with_value_equal_to_raw(): void
    {
        $captured = null;
        add_filter(
            'flux_importer/mapping/transform/does_not_exist',
            function (mixed $value, mixed $raw) use (&$captured): mixed {
                $captured = [$value, $raw];

                return $value;
            },
            10,
            2,
        );

        $result = (new MappingTransforms())->apply('does_not_exist', 'x');

        self::assertSame('x', $result);
        self::assertSame(['x', 'x'], $captured);
    }

    public function test_per_name_transform_filter_can_change_the_value_for_an_unknown_name(): void
    {
        add_filter(
            'flux_importer/mapping/transform/reverse',
            static fn (mixed $value): mixed => strrev((string) $value),
            10,
            1,
        );

        self::assertSame('cba', (new MappingTransforms())->apply('reverse', 'abc'));
    }

    public function test_apply_defaults_record_to_empty_array_for_existing_callers(): void
    {
        $captured = 'not-set';
        add_filter(
            'flux_importer/mapping/transform/trim',
            function (mixed $value, mixed $raw, array $record) use (&$captured): mixed {
                $captured = $record;

                return $value;
            },
            10,
            3,
        );

        (new MappingTransforms())->apply('trim', ' a ');

        self::assertSame([], $captured);
    }
}
