<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportControlEndpoint;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImportControlEndpointTest extends TestCase
{
    private wpdb $wpdb;
    private LogRepository $logs;
    private TransientChunkQueue $queue;
    private ImportControlEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $this->wpdb = new wpdb();
        $this->logs = new LogRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();
        $this->endpoint = new ImportControlEndpoint($this->logs, $this->queue);
    }

    private function makeRequest(string $action, string $importerId): WP_REST_Request
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $req->set_param('action', $action);
        return $req;
    }

    public function test_register_registers_three_control_routes(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/pause/(?P<id>[a-z0-9-]+)', $routes);
        self::assertContains('/import/resume/(?P<id>[a-z0-9-]+)', $routes);
        self::assertContains('/import/cancel/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_pause_transitions_running_to_paused(): void
    {
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertSame('paused', $resp->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('paused', $row['status']);
    }

    public function test_pause_rejects_when_not_running(): void
    {
        $this->logs->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_state', $resp->get_error_code());
    }

    public function test_resume_transitions_paused_to_running(): void
    {
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $resp = $this->endpoint->handleResume($this->makeRequest('resume', 'imp-1'));
        self::assertSame('running', $resp->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('running', $row['status']);
    }

    public function test_cancel_transitions_any_active_state_and_purges_queue(): void
    {
        $this->queue->enqueue('imp-1', 0, [['x' => 1]]);
        $logId = $this->logs->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $resp = $this->endpoint->handleCancel($this->makeRequest('cancel', 'imp-1'));
        self::assertSame('cancelled', $resp->get_data()['data']['status']);
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_no_active_log_returns_409(): void
    {
        $this->logs->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $resp = $this->endpoint->handlePause($this->makeRequest('pause', 'imp-1'));
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_runnable', $resp->get_error_code());
    }
}
