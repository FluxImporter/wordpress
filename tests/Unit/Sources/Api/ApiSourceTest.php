<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Api;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\SourceInterface;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class ApiSourceTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
    }

    public function test_implements_source_interface(): void
    {
        self::assertInstanceOf(SourceInterface::class, new ApiSource(['url' => 'https://x']));
    }

    public function test_fetch_returns_records_from_json_body(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode(['data' => [['id' => 1], ['id' => 2]]])],
        ];

        $source = new ApiSource([
            'url'       => 'https://api.example/items',
            'data_path' => 'data',
        ]);

        self::assertSame([['id' => 1], ['id' => 2]], $source->fetch());
    }

    public function test_fetch_sends_basic_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => '[]']];

        (new ApiSource([
            'url'  => 'https://api.example/items',
            'auth' => ['type' => 'basic', 'username' => 'u', 'password' => 'p'],
        ]))->fetch();

        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('Basic ' . base64_encode('u:p'), $call['args']['headers']['Authorization']);
    }

    public function test_fetch_sends_bearer_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => '[]']];

        (new ApiSource([
            'url'  => 'https://api.example/items',
            'auth' => ['type' => 'bearer', 'token' => 'abc'],
        ]))->fetch();

        self::assertSame('Bearer abc', $GLOBALS['wp_test_http_calls'][0]['args']['headers']['Authorization']);
    }

    public function test_fetch_paginates_page_type_until_empty(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1]])],
            ['status' => 200, 'body' => json_encode([['id' => 2]])],
            ['status' => 200, 'body' => '[]'],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'page', 'param' => 'page', 'limit' => 1, 'max_pages' => 5],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2]], $records);
        self::assertCount(3, $GLOBALS['wp_test_http_calls']);
    }

    public function test_fetch_paginates_offset_type(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1], ['id' => 2]])],
            ['status' => 200, 'body' => json_encode([['id' => 3]])],
            ['status' => 200, 'body' => '[]'],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'offset', 'param' => 'offset', 'limit' => 2, 'max_pages' => 10],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $records);
    }

    public function test_fetch_stops_at_max_pages(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['status' => 200, 'body' => json_encode([['id' => 1]])],
            ['status' => 200, 'body' => json_encode([['id' => 2]])],
            ['status' => 200, 'body' => json_encode([['id' => 3]])],
        ];

        $records = (new ApiSource([
            'url'        => 'https://api.example/items',
            'pagination' => ['type' => 'page', 'param' => 'page', 'limit' => 1, 'max_pages' => 2],
        ]))->fetch();

        self::assertSame([['id' => 1], ['id' => 2]], $records);
    }

    public function test_fetch_returns_empty_on_wp_error(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new WP_Error('http_request_failed', 'network down')];

        self::assertSame([], (new ApiSource(['url' => 'https://x']))->fetch());
    }

    public function test_fetch_returns_empty_on_non_2xx(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 500, 'body' => 'server error']];

        self::assertSame([], (new ApiSource(['url' => 'https://x']))->fetch());
    }

    public function test_validate_false_without_url(): void
    {
        self::assertFalse((new ApiSource([]))->validate());
    }

    public function test_get_metadata_returns_count_after_fetch(): void
    {
        $GLOBALS['wp_test_http_queue'] = [['status' => 200, 'body' => json_encode([['id' => 1]])]];

        $meta = (new ApiSource(['url' => 'https://x']))->getMetadata();
        self::assertSame(1, $meta['count']);
    }
}
