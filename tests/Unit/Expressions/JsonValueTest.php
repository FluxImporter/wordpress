<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Expressions;

use FluxImporter\Expressions\JsonValue;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JsonValueTest extends TestCase
{
    public function test_empty_object_and_empty_array_round_trip_apart(): void
    {
        $value = JsonValue::decode('{"o":{},"a":[],"n":[{}, []]}');

        self::assertTrue(JsonValue::isEmptyObject($value['o']));
        self::assertSame([], $value['a']);
        self::assertTrue(JsonValue::isEmptyObject($value['n'][0]));
        self::assertSame([], $value['n'][1]);
        self::assertSame('{"o":{},"a":[],"n":[{},[]]}', JsonValue::encode($value));
    }

    public function test_top_level_empty_object_round_trips(): void
    {
        self::assertSame('{}', JsonValue::encode(JsonValue::decode('{}')));
        self::assertSame('[]', JsonValue::encode(JsonValue::decode('[]')));
    }

    public function test_empty_object_marker_is_a_fresh_empty_object(): void
    {
        $first = JsonValue::emptyObject();

        self::assertTrue(JsonValue::isEmptyObject($first));
        self::assertNotSame($first, JsonValue::emptyObject());
        self::assertSame('{}', JsonValue::encode($first));
        self::assertFalse(JsonValue::isEmptyObject([]));
        self::assertFalse(JsonValue::isEmptyObject(null));
    }

    public function test_objects_decode_to_arrays(): void
    {
        self::assertSame(['a' => 1, 'b' => ['c' => 'x']], JsonValue::decode('{"a":1,"b":{"c":"x"}}'));
    }

    public function test_template_decoding_keeps_objects_whose_keys_look_like_a_list(): void
    {
        $json = '{"map":{"0":"a","1":"b"},"one":{"1":"x"},"list":["a","b"],"empty":{},"none":[],"deep":[{"0":{"0":1}}]}';
        $value = JsonValue::decodeTemplate($json);

        self::assertIsArray($value);
        self::assertInstanceOf(stdClass::class, $value['map']);
        self::assertSame(['a', 'b'], $value['list']);
        self::assertTrue(JsonValue::isEmptyObject($value['empty']));
        self::assertSame([], $value['none']);
        self::assertSame($json, JsonValue::encode($value));
    }

    public function test_a_stdclass_encodes_as_an_object_whatever_its_keys(): void
    {
        $object = new stdClass();
        $object->{'0'} = 'a';
        $object->{'1'} = ['b'];

        self::assertSame('{"0":"a","1":["b"]}', JsonValue::encode($object));
        self::assertSame('[{"0":"a","1":["b"]}]', JsonValue::encode([$object]));
        self::assertSame('{"1":"x"}', JsonValue::encode([1 => 'x']));
    }

    public function test_integers_above_2_pow_53_decode_as_doubles(): void
    {
        $value = JsonValue::decode('[9007199254740991, 9007199254740993, 123456789012345678, 100000000000000000000, -9007199254740993]');

        self::assertSame(9007199254740991, $value[0]);
        self::assertSame(9007199254740992.0, $value[1]);
        self::assertSame(123456789012345680.0, $value[2]);
        self::assertSame(1e20, $value[3]);
        self::assertSame(-9007199254740992.0, $value[4]);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function numbers(): array
    {
        return [
            'integer' => [3, '3'],
            'integral double' => [4.0, '4'],
            'fraction' => [12.67, '12.67'],
            'double above 2^53' => [123456789012345680.0, '123456789012345680'],
            'exponent from 1e21' => [1e21, '1e+21'],
            'small exponent' => [1e-7, '1e-7'],
            'infinity' => [INF, 'null'],
            'not a number' => [NAN, 'null'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_encode_as_javascript_writes_them(mixed $value, string $expected): void
    {
        self::assertSame($expected, JsonValue::encode($value));
    }

    public function test_big_integers_round_trip_as_javascript_would(): void
    {
        self::assertSame('[123456789012345680,1e+21]', JsonValue::encode(JsonValue::decode('[123456789012345678,1e21]')));
    }

    public function test_strings_encode_as_json_stringify_does(): void
    {
        // JSON.stringify leaves "/", non-ASCII and U+2028 as they are.
        self::assertSame('"a/b é ' . "\u{2028}" . ' \"q\" \n"', JsonValue::encode("a/b é \u{2028} \"q\" \n"));
    }

    public function test_scalars_and_null(): void
    {
        self::assertSame('null', JsonValue::encode(null));
        self::assertSame('true', JsonValue::encode(true));
        self::assertNull(JsonValue::decode('null'));
        self::assertSame('x', JsonValue::decode('"x"'));
    }

    public function test_deep_records_decode(): void
    {
        $json = str_repeat('{"a":', 600) . '1' . str_repeat('}', 600);

        self::assertSame($json, JsonValue::encode(JsonValue::decode($json)));
    }

    public function test_invalid_json_throws(): void
    {
        $this->expectException(JsonException::class);
        JsonValue::decode('{');
    }
}
