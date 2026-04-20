<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FilterRecordsEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FilterRecordsEndpointTest extends TestCase
{
    private FilterRecordsEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->endpoint = new FilterRecordsEndpoint(new RecordFilter());
    }

    public function test_register_registers_filter_records_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/filter-records', $routes);
    }

    public function test_handle_applies_filters_to_records(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['status' => 'pub'], ['status' => 'draft']]);
        $req->set_param('filters', [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']]);
        $req->set_param('logic', 'AND');

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertCount(1, $data);
        self::assertSame('pub', $data[0]['status']);
    }

    public function test_handle_returns_all_records_when_filters_absent(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['a' => 1], ['a' => 2]]);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(2, $data);
    }

    public function test_handle_returns_400_when_records_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('records_required', $resp->get_error_code());
    }

    public function test_handle_returns_400_when_records_not_a_list(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', ['not' => 'a list']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('records_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_filters_not_a_list(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('records', [['a' => 1]]);
        $req->set_param('filters', 'not-a-list');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_filters', $resp->get_error_code());
    }
}
