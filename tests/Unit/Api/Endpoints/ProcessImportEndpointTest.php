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
use FluxImporter\Queue\ChunkQueueInterface;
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
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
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

    public function test_user_importer_routes_to_user_destination(): void
    {
        $this->importers->create([
            'id'            => 'imp-user',
            'name'          => 'Users',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/users'],
            'field_mapping' => [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
                'unique_field' => 'login_id',
            ],
            'post_type'     => 'post',
            'entity_type'   => 'user',
            'unique_field'  => 'login_id',
            'status'        => 'published',
        ]);
        $this->logs->create(['importer_id' => 'imp-user', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
        $this->queue->enqueue('imp-user', 0, [['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com']]);

        $request = new WP_REST_Request('POST', '');
        $request->set_param('importer_id', 'imp-user');
        $request->set_param('chunk_index', 0);
        $request->set_param('resume_offset', 0);

        $response = $this->endpoint->handle($request);

        self::assertSame('completed', $response->get_data()['data']['status']);
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_term_importer_routes_to_term_destination_with_settings_taxonomy(): void
    {
        $this->importers->create([
            'id'            => 'imp-term',
            'name'          => 'Genres',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/genres'],
            'field_mapping' => [
                'title_source' => 'name',
                'slug_id'      => 'meta_slug_id',
                'unique_field' => 'slug_id',
            ],
            'entity_type'   => 'term',
            'settings'      => ['taxonomy' => 'category'],
            'status'        => 'published',
        ]);
        $this->logs->create(['importer_id' => 'imp-term', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
        $this->queue->enqueue('imp-term', 0, [['name' => 'Fiction', 'slug_id' => 'fiction']]);

        $request = new WP_REST_Request('POST', '');
        $request->set_param('importer_id', 'imp-term');
        $request->set_param('chunk_index', 0);
        $request->set_param('resume_offset', 0);

        $response = $this->endpoint->handle($request);

        self::assertSame('completed', $response->get_data()['data']['status']);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
        self::assertSame('category', $GLOBALS['wp_test_term_store'][1]['taxonomy']);
    }

    public function test_missing_entity_type_defaults_to_post(): void
    {
        $this->importers->create([
            'id'            => 'imp-legacy',
            'name'          => 'Legacy',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/legacy'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            // NO entity_type field.
            'status'        => 'published',
        ]);
        $this->logs->create(['importer_id' => 'imp-legacy', 'total_records' => 1, 'total_chunks' => 1, 'status' => 'pending']);
        $this->queue->enqueue('imp-legacy', 0, [['name' => 'Hello', 'sku' => 'h1']]);

        $request = new WP_REST_Request('POST', '');
        $request->set_param('importer_id', 'imp-legacy');
        $request->set_param('chunk_index', 0);
        $request->set_param('resume_offset', 0);

        $response = $this->endpoint->handle($request);

        self::assertSame('completed', $response->get_data()['data']['status']);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_issue_lists_accumulate_across_chunks_instead_of_being_clobbered(): void
    {
        $createdId = $this->importers->create([
            'id'            => 'imp-issues',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        // chunk 0 produces one title_required and one identity_unresolved
        $this->queue->enqueue($createdId, 0, [['sku' => 'a'], ['name' => 'N1']]);
        // chunk 1 produces one further identity_unresolved
        $this->queue->enqueue($createdId, 1, [['name' => 'N2']]);
        $logId = $this->logs->create([
            'importer_id'   => $createdId,
            'status'        => 'pending',
            'total_records' => 3,
            'total_chunks'  => 2,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);

        foreach ([0, 1] as $chunkIndex) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $createdId);
            $req->set_param('chunk_index', $chunkIndex);
            $req->set_param('resume_offset', 0);
            $this->endpoint->handle($req);
        }

        $row = $this->logs->find($logId);
        self::assertSame(3, $row['stats']['failed']);
        self::assertCount(3, $row['stats']['errors']);
        // the earliest chunk's distinct reason must survive, not be overwritten by index
        self::assertContains('title_required', $row['stats']['errors']);
    }

    public function test_issue_lists_stop_growing_at_the_cap(): void
    {
        $createdId = $this->importers->create([
            'id'            => 'imp-cap',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $this->queue->enqueue($createdId, 0, [['sku' => 'z']]);
        $logId = $this->logs->create([
            'importer_id'   => $createdId,
            'status'        => 'pending',
            'total_records' => 1,
            'total_chunks'  => 1,
            'stats'         => [
                'cursor' => ['chunk_index' => 0, 'resume_offset' => 0],
                'errors' => array_fill(0, ChunkedProcessor::MAX_ISSUE_ENTRIES, 'prior'),
            ],
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $createdId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->endpoint->handle($req);

        $row = $this->logs->find($logId);
        self::assertCount(ChunkedProcessor::MAX_ISSUE_ENTRIES, $row['stats']['errors']);
    }

    public function test_cancel_mid_flight_is_not_reverted_to_completed_by_a_stale_process_response(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-cancel-race-completed', totalChunks: 1, totalRecords: 2);

        $processor = new ChunkedProcessor(
            $this->racingQueue($logId),
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );
        $endpoint = new ProcessImportEndpoint($this->importers, $this->logs, $processor);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $response = $endpoint->handle($req);

        // The response is unaffected by the fix — only the DB write is suppressed.
        self::assertSame('completed', $response->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('cancelled', $row['status']);
    }

    public function test_cancel_mid_flight_is_not_reverted_to_paused_by_a_stale_process_response(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-cancel-race-paused', totalChunks: 2, totalRecords: 4);

        $exhausted = new ImportBudget(
            now: static function (): float {
                static $t = 1000.0;
                $t += 100;
                return $t;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
        $processor = new ChunkedProcessor(
            $this->racingQueue($logId),
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            $exhausted,
        );
        $endpoint = new ProcessImportEndpoint($this->importers, $this->logs, $processor);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $response = $endpoint->handle($req);

        self::assertSame('paused', $response->get_data()['data']['status']);
        $row = $this->logs->find($logId);
        self::assertSame('cancelled', $row['status']);
    }

    /**
     * Wraps the real queue so its dequeue() also flips the log to 'cancelled' — simulating
     * ImportControlEndpoint::handleCancel() completing concurrently while this process
     * request is already mid-flight, the normal case in production since the loop is always
     * mid-request when a user clicks Cancel.
     */
    private function racingQueue(int $logId): ChunkQueueInterface
    {
        $queue = $this->queue;
        $logs = $this->logs;

        return new class ($queue, $logs, $logId) implements ChunkQueueInterface {
            public function __construct(
                private readonly ChunkQueueInterface $inner,
                private readonly LogRepository $logs,
                private readonly int $logId
            ) {
            }

            public function enqueue(string $importerId, int $index, array $records): void
            {
                $this->inner->enqueue($importerId, $index, $records);
            }

            public function dequeue(string $importerId, int $index): ?array
            {
                $records = $this->inner->dequeue($importerId, $index);
                $this->logs->update($this->logId, ['status' => 'cancelled']);
                return $records;
            }

            public function purge(string $importerId): void
            {
                $this->inner->purge($importerId);
            }

            public function count(string $importerId): int
            {
                return $this->inner->count($importerId);
            }
        };
    }
}
