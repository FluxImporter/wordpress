<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ActiveRunEndpoint;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ActiveRunEndpointTest extends TestCase
{
    private ImporterRepository $importers;

    private LogRepository $logs;

    private ActiveRunEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $wpdb = new wpdb();
        $this->importers = new ImporterRepository($wpdb);
        $this->logs = new LogRepository($wpdb);
        $this->endpoint = new ActiveRunEndpoint($this->importers, $this->logs);
    }

    private function seedImporter(string $id = 'imp-active'): string
    {
        return $this->importers->create([
            'id'          => $id,
            'name'        => 'X',
            'source_type' => 'api',
            'status'      => 'published',
        ]);
    }

    public function test_register_registers_the_active_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/active/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_returns_404_when_importer_is_unknown(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'nope');
        $resp = $this->endpoint->handle($req);
        self::assertSame('importer_not_found', $resp->get_error_code());
    }

    public function test_returns_null_when_there_is_no_active_run(): void
    {
        $id = $this->seedImporter('imp-none');
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertNull($resp->get_data()['data']);
    }

    public function test_returns_null_when_the_only_run_is_terminal(): void
    {
        $id = $this->seedImporter('imp-done');
        $this->logs->create([
            'importer_id'   => $id,
            'status'        => 'completed',
            'total_records' => 5,
            'total_chunks'  => 1,
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertNull($resp->get_data()['data']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function activeStatusProvider(): array
    {
        return ['pending' => ['pending'], 'running' => ['running'], 'paused' => ['paused']];
    }

    /**
     * @dataProvider activeStatusProvider
     */
    public function test_returns_the_active_run_for_each_active_status(string $status): void
    {
        $id = $this->seedImporter('imp-' . $status);
        $logId = $this->logs->create([
            'importer_id'   => $id,
            'status'        => $status,
            'total_records' => 75,
            'total_chunks'  => 2,
            'started_at'    => '2026-07-30 10:00:00',
            'stats'         => [
                'cursor'    => ['chunk_index' => 1, 'resume_offset' => 40],
                'processed' => 40,
                'created'   => 30,
                'updated'   => 10,
            ],
        ]);

        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame($logId, $data['log_id']);
        self::assertSame($status, $data['status']);
        self::assertSame(75, $data['total_records']);
        self::assertSame(2, $data['total_chunks']);
        self::assertSame(1, $data['chunk_index']);
        self::assertSame(40, $data['resume_offset']);
        self::assertSame('2026-07-30 10:00:00', $data['started_at']);
        self::assertSame(40, $data['stats']['processed']);
    }

    public function test_cursor_defaults_to_zero_when_stats_have_no_cursor(): void
    {
        $id = $this->seedImporter('imp-nocursor');
        $this->logs->create([
            'importer_id'   => $id,
            'status'        => 'running',
            'total_records' => 3,
            'total_chunks'  => 1,
        ]);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame(0, $data['chunk_index']);
        self::assertSame(0, $data['resume_offset']);
        self::assertSame([], $data['stats']);
    }
}
