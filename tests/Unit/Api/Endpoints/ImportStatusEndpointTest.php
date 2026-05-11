<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportStatusEndpoint;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImportStatusEndpointTest extends TestCase
{
    private LogRepository $logs;
    private ImportStatusEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $this->logs = new LogRepository(new wpdb());
        $this->endpoint = new ImportStatusEndpoint($this->logs);
    }

    public function test_register_registers_status_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/status/(?P<id>\d+)', $routes);
    }

    public function test_returns_decoded_log_row(): void
    {
        $logId = $this->logs->create([
            'importer_id'   => 'imp-1',
            'status'        => 'running',
            'total_records' => 50,
            'total_chunks'  => 1,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 12]],
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $logId);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame('running', $data['status']);
        self::assertSame(50, (int) $data['total_records']);
        self::assertSame(12, $data['stats']['cursor']['resume_offset']);
    }

    public function test_returns_404_when_log_missing(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 9999);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('log_not_found', $resp->get_error_code());
    }
}
