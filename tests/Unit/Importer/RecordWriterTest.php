<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\RecordWriter;
use PHPUnit\Framework\TestCase;

/**
 * What a mapped value becomes in post, user or term meta (spec S12). The rest of RecordWriter needs WordPress: see
 * tests/WordPress/RoundTripTest.php, HooksTest.php and JobsApiTest.php.
 */
final class RecordWriterTest extends TestCase
{
    public function test_null_deletes_the_meta(): void
    {
        self::assertNull(RecordWriter::metaValue(null));
    }

    public function test_booleans_are_stored_as_one_and_zero(): void
    {
        self::assertSame('1', RecordWriter::metaValue(true));
        self::assertSame('0', RecordWriter::metaValue(false));
    }

    public function test_numbers_are_stored_as_javascript_prints_them(): void
    {
        self::assertSame('3', RecordWriter::metaValue(3));
        self::assertSame('3', RecordWriter::metaValue(3.0));
        self::assertSame('12.5', RecordWriter::metaValue(12.5));
        self::assertSame('0.1', RecordWriter::metaValue(0.1));
        self::assertSame('1e+21', RecordWriter::metaValue(1e21));
        self::assertSame('-0.000001', RecordWriter::metaValue(-0.000001));
    }

    public function test_text_is_stored_as_is(): void
    {
        self::assertSame('', RecordWriter::metaValue(''));
        self::assertSame(' é "x" ', RecordWriter::metaValue(' é "x" '));
    }

    public function test_lists_and_objects_become_plain_arrays(): void
    {
        $decoded = JsonValue::decode('{"a":[1,{"b":true}],"c":{}}');

        self::assertSame(['a' => [1, ['b' => true]], 'c' => []], RecordWriter::metaValue($decoded));
        self::assertSame(['x', 'y'], RecordWriter::metaValue(['x', 'y']));
    }
}
