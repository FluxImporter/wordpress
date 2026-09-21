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
use FluxImporter\Tests\Support\ThrowingDestination;
use FluxImporter\Tests\Support\ThrowsPartWayDestination;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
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

    // ---------------------------------------------------------------------------------
    // §19.4 run lifecycle actions, and the failure path they needed built first (spec §3.5).
    // ---------------------------------------------------------------------------------

    public function test_chunk_completed_announces_the_runs_accumulated_figures(): void
    {
        // Two chunks of two records each, driven in sequence. The second chunk is what makes
        // this test able to tell the two readings apart at all: on chunk zero the running
        // total and this chunk's delta are both 2, so a single-chunk run would pass either way.
        [$importerId, $logId] = $this->setupRun('imp-chunk-hook', totalChunks: 2, totalRecords: 4);

        $seen = [];
        $rowAtFireTime = [];
        $logs = $this->logs;
        add_action(
            'flux_importer/import/chunk_completed',
            static function (string $id, int $index, array $results) use (
                &$seen,
                &$rowAtFireTime,
                $logs,
                $logId
            ): void {
                $seen[] = [$id, $index, $results];
                $rowAtFireTime[] = $logs->find($logId)['stats'];
            },
            10,
            3,
        );

        foreach ([0, 1] as $chunkIndex) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $importerId);
            $req->set_param('chunk_index', $chunkIndex);
            $req->set_param('resume_offset', 0);
            $this->endpoint->handle($req);
        }

        self::assertCount(2, $seen, 'one announcement per completed chunk');
        self::assertSame($importerId, $seen[1][0]);
        self::assertSame(1, $seen[1][1], 'the index of the chunk that just finished');

        // The run's figures after two chunks of two, not the second chunk's own two.
        self::assertSame(4, $seen[1][2]['processed'], 'the accumulated total, not a per-chunk delta');
        self::assertSame(4, $seen[1][2]['created']);
        // And the argument agrees with the row, because the merge is persisted before the
        // announcement fires: a listener that re-reads sees the same figures it was handed.
        self::assertSame(4, $rowAtFireTime[1]['processed']);
        self::assertSame(4, $rowAtFireTime[1]['created']);
    }

    public function test_chunk_completed_figures_survive_a_chunk_that_pauses_and_resumes(): void
    {
        // The case that decided the argument. ChunkedProcessor resets its counter on every
        // call and loops from $resumeOffset, so a chunk spread over several requests has each
        // request counting only its own slice -- and only the request that finishes the chunk
        // announces. A per-chunk delta would therefore report the last slice (1) for a chunk
        // that did 4, and a listener accumulating it would undercount with no way to notice.
        // This is the path chunking exists to serve, and every other test here drives chunks
        // that finish in a single request, which is why none of them could catch it.
        $importerId = $this->importers->create([
            'id'            => 'imp-resumed-chunk',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $this->queue->enqueue($importerId, 0, [
            ['name' => 'A', 'sku' => 'a'],
            ['name' => 'B', 'sku' => 'b'],
            ['name' => 'C', 'sku' => 'c'],
            ['name' => 'D', 'sku' => 'd'],
        ]);
        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => 4,
            'total_chunks'  => 1,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);

        // A budget that trips after every single record, so this one chunk takes four requests.
        $endpoint = new ProcessImportEndpoint(
            $this->importers,
            $this->logs,
            new ChunkedProcessor(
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
            ),
        );

        $seen = [];
        add_action('flux_importer/import/chunk_completed', static function (
            string $id,
            int $index,
            array $results
        ) use (&$seen): void {
            $seen[] = [$id, $index, $results];
        }, 10, 3);

        $statuses = [];
        $offset = 0;
        for ($call = 0; $call < 4; $call++) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $importerId);
            $req->set_param('chunk_index', 0);
            $req->set_param('resume_offset', $offset);
            $data = $endpoint->handle($req)->get_data()['data'];
            $statuses[] = $data['status'];
            $offset = (int) ($data['resume_offset'] ?? 0);
        }

        // Three pauses then the completion, proving the chunk really was split across requests.
        self::assertSame(['paused', 'paused', 'paused', 'completed'], $statuses);
        self::assertCount(1, $seen, 'only the request that finishes the chunk announces it');
        self::assertSame(
            4,
            $seen[0][2]['processed'],
            "the whole chunk's four records, not the final request's slice of one",
        );
        self::assertSame(4, $seen[0][2]['created']);
        self::assertSame(4, $this->logs->find($logId)['stats']['processed']);
    }

    public function test_chunk_completed_fires_once_per_chunk_across_a_multi_chunk_run(): void
    {
        [$importerId, ] = $this->setupRun('imp-chunk-count', totalChunks: 3, totalRecords: 6);

        $indexes = [];
        add_action('flux_importer/import/chunk_completed', static function (string $id, int $i) use (
            &$indexes
        ): void {
            $indexes[] = $i;
        }, 10, 3);

        foreach ([0, 1, 2] as $chunkIndex) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $importerId);
            $req->set_param('chunk_index', $chunkIndex);
            $req->set_param('resume_offset', 0);
            $this->endpoint->handle($req);
        }

        self::assertSame([0, 1, 2], $indexes);
    }

    public function test_completed_fires_on_the_boundary_path_after_the_row_is_terminal(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-complete-boundary', totalChunks: 1, totalRecords: 2);

        $seen = [];
        $statusAtFireTime = [];
        $logs = $this->logs;
        add_action(
            'flux_importer/import/completed',
            static function (string $id, array $stats) use (&$seen, &$statusAtFireTime, $logs, $logId): void {
                $seen[] = [$id, $stats];
                $statusAtFireTime[] = $logs->find($logId)['status'];
            },
            10,
            2,
        );

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame('completed', $data['status']);
        self::assertCount(1, $seen);
        self::assertSame($importerId, $seen[0][0]);
        self::assertSame(2, $seen[0][1]['processed']);
        self::assertSame('completed', $statusAtFireTime[0], 'the row is terminal before the announcement');
    }

    public function test_completed_fires_on_the_chunk_not_found_path(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-complete-missing', totalChunks: 1, totalRecords: 2);

        $seen = [];
        $statusAtFireTime = [];
        $logs = $this->logs;
        add_action(
            'flux_importer/import/completed',
            static function (string $id, array $stats) use (&$seen, &$statusAtFireTime, $logs, $logId): void {
                $seen[] = [$id, $stats];
                $statusAtFireTime[] = $logs->find($logId)['status'];
            },
            10,
            2,
        );

        // Nothing was ever queued at index 5, so the processor answers chunk_not_found.
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 5);
        $req->set_param('resume_offset', 0);
        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame('completed', $data['status']);
        self::assertCount(1, $seen);
        self::assertSame($importerId, $seen[0][0]);
        self::assertSame('completed', $statusAtFireTime[0]);
        self::assertSame(
            [],
            array_filter($this->firedLifecycleHooks(), static fn (string $h): bool => str_ends_with(
                $h,
                'chunk_completed',
            )),
            'no chunk ran, so no chunk announced itself',
        );
    }

    public function test_completed_fires_exactly_once_across_a_whole_run(): void
    {
        [$importerId, ] = $this->setupRun('imp-complete-once', totalChunks: 2, totalRecords: 4);

        $fired = 0;
        add_action('flux_importer/import/completed', static function () use (&$fired): void {
            ++$fired;
        }, 10, 2);

        // Drive the run past its last chunk the way the browser loop does, then once more:
        // the extra call is refused as not_runnable and must not announce a second completion.
        foreach ([0, 1, 2] as $chunkIndex) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('importer_id', $importerId);
            $req->set_param('chunk_index', $chunkIndex);
            $req->set_param('resume_offset', 0);
            $this->endpoint->handle($req);
        }

        self::assertSame(1, $fired);
        // The whole lifecycle a run emits from this endpoint, in order: one announcement per
        // chunk, then the run's own, with the chunk's ahead of the run's in the last request.
        self::assertSame(
            [
                'flux_importer/import/chunk_completed',
                'flux_importer/import/chunk_completed',
                'flux_importer/import/completed',
            ],
            $this->firedLifecycleHooks(),
        );
    }

    public function test_a_paused_run_fires_no_lifecycle_action(): void
    {
        [$importerId, ] = $this->setupRun('imp-pause-silent');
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
        // Pausing is the budget asking to be called again, not an outcome.
        self::assertSame([], $this->firedLifecycleHooks());
    }

    public function test_a_cancelled_run_does_not_announce_completion_on_the_boundary_path(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-cancel-silent', totalChunks: 1, totalRecords: 2);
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
        $endpoint->handle($req);

        self::assertSame('cancelled', $this->logs->find($logId)['status']);
        self::assertNotContains('flux_importer/import/completed', $this->firedLifecycleHooks());
        // The chunk itself genuinely finished and its figures reached the row, so that stays
        // announced — only the run's outcome is withheld, matching the suppressed status write.
        self::assertContains('flux_importer/import/chunk_completed', $this->firedLifecycleHooks());
    }

    public function test_a_cancelled_run_does_not_announce_completion_on_the_chunk_not_found_path(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-cancel-silent-missing', totalChunks: 1, totalRecords: 2);
        $processor = new ChunkedProcessor(
            $this->racingQueue($logId),
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );
        $endpoint = new ProcessImportEndpoint($this->importers, $this->logs, $processor);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 5);
        $req->set_param('resume_offset', 0);
        $endpoint->handle($req);

        self::assertSame('cancelled', $this->logs->find($logId)['status']);
        self::assertSame([], $this->firedLifecycleHooks());
    }

    public function test_a_throwing_destination_ends_the_run_failed_instead_of_leaving_it_running(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-throws', totalChunks: 1, totalRecords: 2);
        $this->useThrowingDestination();

        $seen = [];
        $rowAtFireTime = [];
        $logs = $this->logs;
        add_action(
            'flux_importer/import/failed',
            static function (string $id, \Throwable $e) use (&$seen, &$rowAtFireTime, $logs, $logId): void {
                $seen[] = [$id, $e];
                $rowAtFireTime[] = $logs->find($logId);
            },
            10,
            2,
        );

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);

        // Without the failure path this never returns: the throw reaches the REST dispatcher.
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('import_failed', $resp->get_error_code());
        self::assertSame(500, $resp->get_error_data()['status']);

        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status'], 'a dead run must not stay on running for ever');
        self::assertNotNull($row['completed_at']);
        self::assertSame(ThrowingDestination::MESSAGE, $row['stats']['failure']['message']);
        self::assertSame(RuntimeException::class, $row['stats']['failure']['type']);
        self::assertSame(0, $row['stats']['failure']['chunk_index']);
        self::assertContains('run_failed:' . ThrowingDestination::MESSAGE, $row['stats']['errors']);

        self::assertCount(1, $seen);
        self::assertSame($importerId, $seen[0][0]);
        self::assertSame(ThrowingDestination::MESSAGE, $seen[0][1]->getMessage());
        // The throwable the destination actually raised, not ChunkFailedException, which is
        // only how the chunk's partial figures travel out and must never reach a listener.
        // assertInstanceOf(RuntimeException::class) would not catch that — the wrapper extends
        // it — so the class is asserted exactly.
        self::assertSame(RuntimeException::class, $seen[0][1]::class);
        // The action fires after the terminal write, so a listener inspecting the row sees the
        // state it will keep rather than one about to change.
        self::assertSame('failed', $rowAtFireTime[0]['status']);
        self::assertSame(ThrowingDestination::MESSAGE, $rowAtFireTime[0]['stats']['failure']['message']);
    }

    public function test_a_mid_chunk_throw_records_what_the_chunk_actually_wrote(): void
    {
        $importerId = $this->importers->create([
            'id'            => 'imp-partial-throw',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $this->queue->enqueue($importerId, 0, [
            ['name' => 'A', 'sku' => 'a'],
            ['name' => 'B', 'sku' => 'b'],
            ['name' => 'C', 'sku' => 'c'],
            ['name' => 'D', 'sku' => 'd'],
        ]);
        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => 4,
            'total_chunks'  => 1,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);

        // Two records land for real, the third raises.
        ThrowsPartWayDestination::arm(2);
        add_filter(
            'flux_importer/destinations',
            static fn (array $destinations): array => array_merge(
                $destinations,
                ['post' => ThrowsPartWayDestination::class],
            ),
        );

        $statsAtFireTime = [];
        $logs = $this->logs;
        add_action('flux_importer/import/failed', static function () use (&$statsAtFireTime, $logs, $logId): void {
            $statsAtFireTime[] = $logs->find($logId)['stats'];
        }, 10, 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);

        // Two posts are genuinely in the database. A row saying the run did nothing would be
        // telling the administrator something the database contradicts.
        self::assertCount(2, $GLOBALS['wp_test_posts']);

        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status']);
        self::assertSame(2, $row['stats']['processed'], 'the records the chunk actually got through');
        self::assertSame(2, $row['stats']['created']);
        self::assertSame(ThrowsPartWayDestination::MESSAGE, $row['stats']['failure']['message']);
        // The listener is told the truth too, not a figure corrected after it ran.
        self::assertSame(2, $statsAtFireTime[0]['processed']);
        self::assertSame(2, $statsAtFireTime[0]['created']);
    }

    public function test_a_mid_chunk_throw_keeps_the_partial_work_of_earlier_chunks_too(): void
    {
        // The accumulation on the failure path must behave like the one on the happy path:
        // add to what earlier chunks banked rather than replace it.
        $importerId = $this->importers->create([
            'id'            => 'imp-partial-throw-multi',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);
        $this->queue->enqueue($importerId, 0, [['name' => 'A', 'sku' => 'a'], ['name' => 'B', 'sku' => 'b']]);
        $this->queue->enqueue($importerId, 1, [['name' => 'C', 'sku' => 'c'], ['name' => 'D', 'sku' => 'd']]);
        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => 4,
            'total_chunks'  => 2,
            'stats'         => ['cursor' => ['chunk_index' => 0, 'resume_offset' => 0]],
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->endpoint->handle($req);
        self::assertSame(2, $this->logs->find($logId)['stats']['processed'], 'chunk zero banked');

        // Chunk one gets one record through, then raises.
        ThrowsPartWayDestination::arm(1);
        add_filter(
            'flux_importer/destinations',
            static fn (array $destinations): array => array_merge(
                $destinations,
                ['post' => ThrowsPartWayDestination::class],
            ),
        );

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 1);
        $req->set_param('resume_offset', 0);
        self::assertInstanceOf(\WP_Error::class, $this->endpoint->handle($req));

        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status']);
        self::assertSame(3, $row['stats']['processed'], "chunk zero's two plus the one chunk one got through");
        self::assertSame(3, $row['stats']['created']);
    }

    public function test_the_failure_response_carries_nothing_from_the_exception(): void
    {
        [$importerId, ] = $this->setupRun('imp-throws-quiet', totalChunks: 1, totalRecords: 2);
        $this->useThrowingDestination();

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        $body = $resp->get_error_message() . ' ' . var_export($resp->get_error_data(), true);
        self::assertStringNotContainsString('/var/www', $body, 'an absolute server path must never be echoed');
        self::assertStringNotContainsString('flux-secret-9f3', $body);
        self::assertStringNotContainsString('Unable to write', $body);
        self::assertNotSame('', $resp->get_error_message());
    }

    public function test_a_throwing_listener_ends_the_run_rather_than_escaping_the_request(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-listener-throws', totalChunks: 1, totalRecords: 2);

        // This slice handed third parties four places to run code inside a run, so a listener
        // that raises is no longer hypothetical. It must land on the same failure path.
        add_action('flux_importer/import/record_created', static function (): void {
            throw new LogicException('listener exploded reading /home/someone/private.txt');
        }, 10, 3);

        $seen = [];
        add_action('flux_importer/import/failed', static function (string $id, \Throwable $e) use (&$seen): void {
            $seen[] = [$id, $e];
        }, 10, 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('import_failed', $resp->get_error_code());
        self::assertSame('failed', $this->logs->find($logId)['status']);
        self::assertCount(1, $seen);
        self::assertInstanceOf(LogicException::class, $seen[0][1]);
        $body = $resp->get_error_message() . ' ' . var_export($resp->get_error_data(), true);
        self::assertStringNotContainsString('/home/someone', $body);
    }

    public function test_a_throwing_chunk_completed_listener_cannot_strand_the_row_on_running(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-announce-throws', totalChunks: 2, totalRecords: 4);

        // chunk_completed is announced after the chunk's own work is done but before the run
        // reaches any terminal state, so a listener that raises there would reopen the very
        // defect this task closes: a row left on `running` with nothing coming to change it.
        add_action('flux_importer/import/chunk_completed', static function (): void {
            throw new LogicException('announcement listener exploded');
        }, 10, 3);

        $seen = [];
        add_action('flux_importer/import/failed', static function (string $id, \Throwable $e) use (&$seen): void {
            $seen[] = [$id, $e];
        }, 10, 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('import_failed', $resp->get_error_code());
        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status']);
        self::assertNotNull($row['completed_at']);
        // The chunk's work survives the throw: it reached the row before the announcement.
        self::assertSame(2, $row['stats']['processed']);
        self::assertCount(1, $seen);
        self::assertInstanceOf(LogicException::class, $seen[0][1]);
    }

    public function test_a_throwing_completed_listener_leaves_the_run_completed(): void
    {
        // The other half of the rule the two tests above pin. Lifecycle actions that fire
        // BEFORE their terminal write are guarded, because a raising listener would strand
        // the row mid-state. The completion announcements deliberately are not: they fire
        // after the terminal write, so a throw there costs the response and nothing else --
        // the run has already resolved and stays resolved.
        //
        // Without this test a future contributor could wrap import/completed in the same
        // try/catch as chunk_completed, converting every successful run with a noisy listener
        // into a failed one, and the suite would stay green while doing it.
        [$importerId, $logId] = $this->setupRun('imp-completed-throws', totalChunks: 1, totalRecords: 2);

        add_action('flux_importer/import/completed', static function (): void {
            throw new LogicException('completion listener exploded');
        }, 10, 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);

        try {
            $this->endpoint->handle($req);
            self::fail('the unguarded announcement must let the listener throw escape');
        } catch (LogicException $e) {
            self::assertSame('completion listener exploded', $e->getMessage());
        }

        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status'], 'a resolved run must not be reopened by a noisy listener');
        self::assertNotNull($row['completed_at']);
        self::assertSame(2, $row['stats']['processed']);
        self::assertNotContains('flux_importer/import/failed', $this->firedLifecycleHooks());
    }

    public function test_a_throwing_failed_listener_leaves_the_run_failed(): void
    {
        // Same rule at the other terminal state. import/failed fires after the row reaches
        // `failed`, so a listener raising there must not send the run round the failure path
        // a second time or leave it on anything but `failed`.
        [$importerId, $logId] = $this->setupRun('imp-failed-throws', totalChunks: 1, totalRecords: 2);
        $this->useThrowingDestination();

        add_action('flux_importer/import/failed', static function (): void {
            throw new LogicException('failure listener exploded');
        }, 10, 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);

        try {
            $this->endpoint->handle($req);
            self::fail('the unguarded announcement must let the listener throw escape');
        } catch (LogicException $e) {
            self::assertSame('failure listener exploded', $e->getMessage());
        }

        $row = $this->logs->find($logId);
        self::assertSame('failed', $row['status']);
        self::assertNotNull($row['completed_at']);
        self::assertSame(ThrowingDestination::MESSAGE, $row['stats']['failure']['message'], 'the real cause is kept');
        self::assertSame(
            ['flux_importer/import/failed'],
            $this->firedLifecycleHooks(),
            'the failure is announced exactly once, not once per trip through the failure path',
        );
    }

    public function test_a_run_that_is_cancelled_mid_flight_and_then_throws_stays_cancelled(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-cancel-then-throw', totalChunks: 1, totalRecords: 2);
        $this->useThrowingDestination();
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
        $resp = $endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        $row = $this->logs->find($logId);
        // Terminal either way, so the stuck-row defect is still fixed — but the user's own
        // decision wins over an outcome write, exactly as it does on the completion paths.
        self::assertSame('cancelled', $row['status']);
        self::assertSame(ThrowingDestination::MESSAGE, $row['stats']['failure']['message'], 'the cause is kept');
        self::assertSame([], $this->firedLifecycleHooks());
    }

    public function test_a_run_that_completes_normally_fires_no_failure_action(): void
    {
        [$importerId, $logId] = $this->setupRun('imp-no-failure', totalChunks: 1, totalRecords: 2);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->endpoint->handle($req);

        self::assertSame('completed', $this->logs->find($logId)['status']);
        self::assertNotContains('flux_importer/import/failed', $this->firedLifecycleHooks());
    }

    /**
     * Swaps the post destination for one whose write raises.
     */
    private function useThrowingDestination(): void
    {
        add_filter(
            'flux_importer/destinations',
            static fn (array $destinations): array => array_merge(
                $destinations,
                ['post' => ThrowingDestination::class],
            ),
        );
    }

    /**
     * The four run-lifecycle hook names fired during this test, in order. do_action() records
     * every call whether or not anything listens, so "fires nothing" is assertable directly.
     *
     * @return list<string>
     */
    private function firedLifecycleHooks(): array
    {
        $lifecycle = [
            'flux_importer/import/started',
            'flux_importer/import/chunk_completed',
            'flux_importer/import/completed',
            'flux_importer/import/failed',
        ];

        $fired = [];
        foreach ($GLOBALS['wp_test_calls']['do_action'] ?? [] as $call) {
            if (in_array($call['hook'], $lifecycle, true)) {
                $fired[] = $call['hook'];
            }
        }

        return $fired;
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
