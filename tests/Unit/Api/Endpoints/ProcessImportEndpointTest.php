<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ProcessImportEndpoint;
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ProcessImportEndpointTest extends TestCase
{
    private wpdb $wpdb;

    private ImporterRepository $importers;

    private LogRepository $logs;

    private TransientChunkQueue $queue;

    private ProcessImportEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        DestinationRegistry::reset();

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );
        $this->endpoint = new ProcessImportEndpoint(
            $this->importers,
            $this->logs,
            $processor,
        );
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function setupRun(string $importerId = 'imp-run', int $totalChunks = 1, int $totalRecords = 2): array
    {
        $createdId = $this->importers->create([
            'id'            => $importerId,
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        for ($i = 0; $i < $totalChunks; $i++) {
            $this->queue->enqueue(
                $createdId,
                $i,
                [
                    ['name' => "A{$i}", 'sku' => "a{$i}"],
                    ['name' => "B{$i}", 'sku' => "b{$i}"],
                ],
            );
        }
        $logId = $this->logs->create([
            'importer_id'   => $createdId,
            'status'        => 'pending',
            'total_records' => $totalRecords,
            'total_chunks'  => $totalChunks,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);
        return [$createdId, $logId];
    }

    public function test_register_registers_process_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/process', $routes);
    }

    public function test_first_call_advances_state_to_running(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-first');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertSame('completed', $data['status']);
        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status']);
        self::assertNotNull($row['started_at']);
        self::assertNotNull($row['completed_at']);
    }

    public function test_missing_offset_returns_400(): void
    {
        [$importerId, ] = $this->setupRun('imp-no-offset');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('missing_offset', $resp->get_error_code());
    }

    public function test_missing_importer_id_returns_400(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('missing_importer_id', $resp->get_error_code());
    }

    public function test_no_active_log_returns_409(): void
    {
        $importerId = $this->importers->create([
            'id'            => 'imp-no-log',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_runnable', $resp->get_error_code());
    }

    public function test_advances_to_next_chunk_when_more_chunks_remain(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-multi', totalChunks: 3, totalRecords: 6);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame('running', $data['status']);
        self::assertSame(1, $data['next_chunk_index']);
        self::assertSame(0, $data['resume_offset']);
        $row = $this->logs->find($logId);
        self::assertSame('running', $row['status']);
        self::assertSame(1, $row['stats']['cursor']['chunk_index']);
    }

    public function test_returns_pause_response_when_processor_pauses(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-pause');
        $exhausted = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(
                now: static function (): float {
                    static $t = 1000.0;
                    $t += 100;
                    return $t;
                },
                mem: static fn (): int => 1024,
                memoryLimitBytes: 1024 * 1024,
            ),
        );
        $endpoint = new ProcessImportEndpoint($this->importers, $this->logs, $exhausted);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $data = $endpoint->handle($req)->get_data()['data'];
        self::assertSame('paused', $data['status']);
        self::assertSame(0, $data['chunk_index']);
        self::assertSame(1, $data['resume_offset']);
        $row = $this->logs->find($logId);
        self::assertSame('paused', $row['status']);
    }
}
