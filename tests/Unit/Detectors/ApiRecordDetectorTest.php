<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use PHPUnit\Framework\TestCase;

final class ApiRecordDetectorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
    }

    public function test_detect_probes_api_once_and_forwards_body_to_json_detector(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode(['data' => ['items' => [['id' => 1], ['id' => 2]]]]), 'status' => 200],
        ];
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url'       => 'https://api.example/items',
            'auth_type' => 'none',
        ]);
        self::assertCount(1, $GLOBALS['wp_test_http_calls']);
        self::assertSame('data.items', $candidates[0]['path']);
    }

    public function test_detect_returns_empty_on_http_error(): void
    {
        $GLOBALS['wp_test_http_queue'] = [new \WP_Error('http_fail', 'down')];
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url' => 'https://api.example/items',
        ]);
        self::assertSame([], $candidates);
    }

    public function test_detect_returns_empty_when_url_missing(): void
    {
        $candidates = (new ApiRecordDetector(new JsonRecordDetector()))->detect([]);
        self::assertSame([], $candidates);
        self::assertSame([], $GLOBALS['wp_test_http_calls']);
    }

    public function test_detect_sends_bearer_auth_header(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => '[]', 'status' => 200],
        ];
        (new ApiRecordDetector(new JsonRecordDetector()))->detect([
            'url'       => 'https://api.example/items',
            'auth_type' => 'bearer',
            'auth'      => ['token' => 'secret'],
        ]);
        $call = $GLOBALS['wp_test_http_calls'][0];
        self::assertSame('Bearer secret', $call['args']['headers']['Authorization']);
    }
}
