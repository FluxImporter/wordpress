<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Integration;

use FluxImporter\Api\Endpoints\PrepareImportEndpoint;
use FluxImporter\Api\Endpoints\ProcessImportEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use wpdb;

final class ImporterRunTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private TransientChunkQueue $queue;
    private PrepareImportEndpoint $prepare;
    private ProcessImportEndpoint $process;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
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
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        SourceRegistry::reset();
        DestinationRegistry::reset();

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $files = new FileRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $factory = new SourceFactory();
        $resolver = new FileResolver($files);
        $validator = new ImporterValidator($factory, SourceRegistry::getInstance());
        $reconciliation = new ReconciliationService();
        $filter = new RecordFilter();
        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );

        $this->prepare = new PrepareImportEndpoint(
            $this->importers,
            $this->logs,
            $factory,
            $resolver,
            $validator,
            $filter,
            $reconciliation,
            $this->queue,
            new SettingsStore(new SettingsSchema()),
        );
        $this->process = new ProcessImportEndpoint($this->importers, $this->logs, $processor);
    }

    public function test_full_run_creates_posts_and_completes_log(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $importerId = $this->importers->create([
            'id'            => 'imp-full-run',
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // Prepare
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $resp = $this->prepare->handle($req);
        $logId = (int) $resp->get_data()['data']['log_id'];
        self::assertSame(3, $resp->get_data()['data']['total_records']);

        // Process - single chunk
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        $row = $this->logs->find($logId);
        self::assertSame('completed', $row['status']);
        self::assertSame(3, $row['stats']['processed']);
        self::assertSame(3, $row['stats']['created']);
        self::assertCount(3, $GLOBALS['wp_test_posts']);
    }

    public function test_second_run_with_one_fewer_record_flags_removed(): void
    {
        $first = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
        ]);
        $second = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => $first, 'status' => 200],
            ['body' => $second, 'status' => 200],
        ];

        $importerId = $this->importers->create([
            'id'            => 'imp-reconcile',
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // First run - populate
        $this->runOnce($importerId);

        // Second run - one record gone
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $resp = $this->prepare->handle($req);
        self::assertSame(1, $resp->get_data()['data']['reconciliation']['removed']);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->process->handle($req);

        $statuses = array_column($GLOBALS['wp_test_posts'], 'post_status');
        self::assertContains('removed', $statuses);
    }

    public function test_multi_chunk_run_completes_across_two_process_calls(): void
    {
        $records = [];
        for ($i = 0; $i < 75; $i++) {
            $records[] = ['name' => "R{$i}", 'sku' => "s{$i}"];
        }
        $GLOBALS['wp_test_http_queue'] = [['body' => json_encode($records), 'status' => 200]];

        $importerId = $this->importers->create([
            'id'            => 'imp-multi-chunk',
            'name'          => 'Run',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        self::assertSame(2, $prep->get_data()['data']['total_chunks']);
        $logId = (int) $prep->get_data()['data']['log_id'];

        // Chunk 0
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('running', $resp->get_data()['data']['status']);

        // Chunk 1
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 1);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        $row = $this->logs->find($logId);
        self::assertSame(75, $row['stats']['processed']);
        self::assertCount(75, $GLOBALS['wp_test_posts']);
    }

    public function test_user_importer_full_run_creates_users(): void
    {
        $payload = json_encode([
            ['name' => 'Alice', 'login' => 'alice', 'email' => 'alice@example.com'],
            ['name' => 'Bob',   'login' => 'bob',   'email' => 'bob@example.com'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $importerId = $this->importers->create([
            'id'            => 'imp-users',
            'name'          => 'Users',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/users'],
            'field_mapping' => [
                'title_source' => 'name',
                'name'         => 'meta_login_meta',
                'login'        => 'user_login',
                'email'        => 'user_email',
            ],
            'entity_type'   => 'user',
            'unique_field'  => 'login_meta',
            'status'        => 'published',
        ]);

        // Prepare.
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        self::assertSame(2, $prep->get_data()['data']['total_records']);
        self::assertSame(['removed' => 0, 'restored' => 0], $prep->get_data()['data']['reconciliation']);

        // Process — single chunk.
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        self::assertCount(2, $GLOBALS['wp_test_users']);
        $first = reset($GLOBALS['wp_test_users']);
        self::assertSame('alice', $first['user_login']);
        self::assertSame('Alice', $first['display_name']);
        self::assertSame(
            $importerId,
            $GLOBALS['wp_test_usermeta'][$first['ID']][\FluxImporter\Destination\PostDestination::META_IMPORTER_ID],
        );
    }

    public function test_term_importer_full_run_creates_terms_in_taxonomy(): void
    {
        $payload = json_encode([
            ['name' => 'Fiction',     'slug' => 'fiction'],
            ['name' => 'Non-Fiction', 'slug' => 'non-fiction'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $importerId = $this->importers->create([
            'id'            => 'imp-terms',
            'name'          => 'Genres',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/genres'],
            'field_mapping' => [
                'title_source' => 'name',
                'name'         => 'meta_slug_meta',
                'slug'         => 'term_slug',
            ],
            'entity_type'   => 'term',
            'settings'      => ['taxonomy' => 'category'],
            'unique_field'  => 'slug_meta',
            'status'        => 'published',
        ]);

        // Prepare.
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $prep = $this->prepare->handle($req);
        self::assertSame(2, $prep->get_data()['data']['total_records']);

        // Process.
        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $resp = $this->process->handle($req);
        self::assertSame('completed', $resp->get_data()['data']['status']);

        self::assertCount(2, $GLOBALS['wp_test_term_store']);
        foreach ($GLOBALS['wp_test_term_store'] as $term) {
            self::assertSame('category', $term['taxonomy']);
        }
    }

    private function runOnce(string $importerId): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $importerId);
        $this->prepare->handle($req);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('importer_id', $importerId);
        $req->set_param('chunk_index', 0);
        $req->set_param('resume_offset', 0);
        $this->process->handle($req);
    }
}
