<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\JsonProcessor;
use JsonException;
use PHPUnit\Framework\TestCase;

final class JsonProcessorTest extends TestCase
{
    public function test_decode_returns_associative_array(): void
    {
        $result = (new JsonProcessor())->decode('{"a":1,"b":"x"}');
        self::assertSame(['a' => 1, 'b' => 'x'], $result);
    }

    public function test_decode_throws_on_invalid_json(): void
    {
        $this->expectException(JsonException::class);
        (new JsonProcessor())->decode('{ not json');
    }

    public function test_extract_returns_root_list_when_path_empty(): void
    {
        $records = (new JsonProcessor())->extract([['id' => 1], ['id' => 2]], '');
        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_extract_navigates_dot_notation(): void
    {
        $decoded = ['data' => ['items' => [['id' => 1], ['id' => 2]]]];
        $records = (new JsonProcessor())->extract($decoded, 'data.items');
        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_extract_wraps_single_record_in_list(): void
    {
        $decoded = ['item' => ['id' => 42, 'name' => 'x']];
        $records = (new JsonProcessor())->extract($decoded, 'item');
        self::assertSame([['id' => 42, 'name' => 'x']], $records);
    }

    public function test_extract_returns_empty_array_when_path_missing(): void
    {
        $records = (new JsonProcessor())->extract(['a' => 1], 'data.nope');
        self::assertSame([], $records);
    }
}
