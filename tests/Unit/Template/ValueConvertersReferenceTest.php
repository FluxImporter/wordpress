<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\TestCase;

/**
 * `ValueConverters::reference`, EmDash's `referenceConverter` (engine/links.ts; parity slice 11, spec D1).
 */
final class ValueConvertersReferenceTest extends TestCase
{
    public function test_splits_trims_and_drops_empty_and_repeated_items(): void
    {
        $convert = ValueConverters::reference([], false);

        self::assertSame(['ok' => true, 'value' => ['a', 'b', 'c']], $convert(' a, b,,a ,c '));
        self::assertSame(['ok' => true, 'value' => ['x|y']], $convert('x|y'), 'the default separator is a comma');
        self::assertSame(['ok' => true, 'value' => ['1', '2.5', 'true']], $convert([1, 2.5, true, null, '']));
        self::assertSame(['ok' => true, 'value' => ['7']], $convert(7));
        self::assertSame(['ok' => true, 'value' => null], $convert(null), 'no item is an empty value');
        self::assertSame(['ok' => true, 'value' => null], $convert(' , '));
        self::assertSame(['ok' => true, 'value' => ['p', 'q']], ValueConverters::reference(['separator' => '|'], false)('p|q'));
    }

    public function test_at_most_fifty_items_or_one_for_a_single_field(): void
    {
        $many = implode(',', range(1, 51));

        self::assertSame(
            ['ok' => false, 'code' => 'too_many_items', 'message' => '51 items; at most 50 are allowed'],
            ValueConverters::reference([], false)($many),
        );
        self::assertTrue(ValueConverters::reference([], false)(implode(',', range(1, 50)))['ok']);
        self::assertSame(
            ['ok' => false, 'code' => 'too_many_items', 'message' => '2 items; at most 1 is allowed'],
            ValueConverters::reference([], true)('a,b'),
        );
    }

    public function test_items_are_at_most_200_characters_or_256_for_keys(): void
    {
        $long = str_repeat('a', 201);
        $key = str_repeat('k', 257);

        self::assertSame(
            ['ok' => false, 'code' => 'too_long', 'message' => '"' . str_repeat('a', 40) . '…" is longer than 200 characters'],
            ValueConverters::reference(['match' => 'slug'], false)($long),
        );
        self::assertTrue(ValueConverters::reference(['match' => 'key'], false)(str_repeat('k', 256))['ok']);
        self::assertSame('too_long', ValueConverters::reference(['match' => 'key'], false)($key)['code'] ?? null);
    }

    public function test_objects_are_not_scalar(): void
    {
        $convert = ValueConverters::reference([], false);

        self::assertSame('not_scalar', $convert(JsonValue::decode('{"a": 1}'))['code'] ?? null);
        self::assertSame(
            ['ok' => false, 'code' => 'not_scalar', 'message' => 'Expected a list of single values, found an object or array in it'],
            $convert(JsonValue::decode('[1, [2]]')),
        );
    }
}
