<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\SourcePaths;
use PHPUnit\Framework\TestCase;

/**
 * `resolvePath` and the path checks of sources/paths.ts.
 */
final class SourcePathsTest extends TestCase
{
    public function test_csv_reads_a_column_by_its_whole_name(): void
    {
        $row = JsonValue::decode('{"a.b": "1", "a": "2"}');

        self::assertSame('1', SourcePaths::resolve($row, 'a.b', 'csv'));
        self::assertSame('2', SourcePaths::resolve($row, 'a', 'csv'));
        self::assertNull(SourcePaths::resolve($row, 'c', 'csv'));
        self::assertSame('none', SourcePaths::resolve($row, 'c', 'csv', 'none'));
    }

    public function test_json_walks_own_keys_and_stops_at_an_array(): void
    {
        $record = JsonValue::decode('{"a": {"b": null, "list": [1, 2]}, "e": {}}');

        self::assertNull(SourcePaths::resolve($record, 'a.b', 'json', 'missing'));
        self::assertSame([1, 2], SourcePaths::resolve($record, 'a.list.0', 'json'));
        self::assertSame('missing', SourcePaths::resolve($record, 'a.c', 'json', 'missing'));
        self::assertEquals(JsonValue::emptyObject(), SourcePaths::resolve($record, 'e', 'json'));
    }

    public function test_xml_reads_elements_attributes_and_text(): void
    {
        $record = JsonValue::decode('{"@id": "7", "title": {"@lang": "en", "#text": "Hi"}, "empty": {"@x": "1"}}');

        self::assertSame('7', SourcePaths::resolve($record, '@id', 'xml'));
        self::assertSame('Hi', SourcePaths::resolve($record, 'title', 'xml'));
        self::assertSame('en', SourcePaths::resolve($record, 'title/@lang', 'xml'));
        self::assertSame('Hi', SourcePaths::resolve($record, 'title/#text', 'xml'));
        self::assertSame('', SourcePaths::resolve($record, 'empty', 'xml'));
    }

    public function test_path_problems(): void
    {
        self::assertTrue(SourcePaths::isFlat('csv'));
        self::assertFalse(SourcePaths::isFlat('json'));
        self::assertNull(SourcePaths::pathProblem('a.b', 'json'));
        self::assertNotNull(SourcePaths::pathProblem('a..b', 'json'));
        self::assertNotNull(SourcePaths::pathProblem('1bad', 'xml'));
        self::assertNull(SourcePaths::recordsPathProblem('feed/item', 'xml'));
        self::assertNotNull(SourcePaths::recordsPathProblem('feed/@item', 'xml'));
    }
}
