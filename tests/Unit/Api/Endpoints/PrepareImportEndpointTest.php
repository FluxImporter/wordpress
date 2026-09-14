<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PrepareImportEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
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

final class PrepareImportEndpointTest extends TestCase
{
    private wpdb $wpdb;
    private ImporterRepository $importers;
    private LogRepository $logs;
    private FileRepository $files;
    private TransientChunkQueue $queue;
    private PrepareImportEndpoint $endpoint;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        SourceRegistry::reset();

        $this->wpdb = new wpdb();
        $this->importers = new ImporterRepository($this->wpdb);
        $this->logs = new LogRepository($this->wpdb);
        $this->files = new FileRepository($this->wpdb);
        $this->queue = new TransientChunkQueue();

        $this->endpoint = new PrepareImportEndpoint(
            $this->importers,
            $this->logs,
            new SourceFactory(),
            new FileResolver($this->files),
            new ImporterValidator(new SourceFactory(), SourceRegistry::getInstance()),
            new RecordFilter(),
            new ReconciliationService(),
            $this->queue,
            new SettingsStore(new SettingsSchema()),
        );
    }

    private function publishedApiImporter(string $url, string $unique = 'sku'): string
    {
        return $this->importers->create([
            'id'            => 'imp-' . uniqid(),
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => $url],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => $unique,
            'status'        => 'published',
        ]);
    }

    public function test_register_registers_prepare_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/import/prepare/(?P<id>[a-z0-9-]+)', $routes);
    }

    public function test_happy_path_returns_log_id_and_chunks(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];

        $id = $this->publishedApiImporter('https://api.example/data');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertArrayHasKey('log_id', $data);
        self::assertSame(2, $data['total_records']);
        self::assertSame(1, $data['total_chunks']);
        self::assertArrayHasKey('reconciliation', $data);
    }

    public function test_purges_queue_before_enqueue(): void
    {
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $this->queue->enqueue($id, 99, [['stale' => true]]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $this->endpoint->handle($req);

        self::assertNull($this->queue->dequeue($id, 99));
    }

    public function test_rejects_when_active_log_exists(): void
    {
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $this->logs->create(['importer_id' => $id, 'status' => 'running']);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('run_in_progress', $resp->get_error_code());
    }

    public function test_rejects_when_importer_not_published(): void
    {
        $id = $this->importers->create([
            'id'            => 'imp-draft',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
            'status'        => 'draft',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_publishable', $resp->get_error_code());
    }

    public function test_rejects_unknown_importer_with_404(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'does-not-exist');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('importer_not_found', $resp->get_error_code());
    }

    /**
     * THE CRITICAL. A row published before a server path was refused at the write keeps
     * its `published` status, so it never passes back through the publish guard — and
     * this route only checks that status before handing the stored config to resolve(),
     * which returns a config carrying a `path` untouched. The file's contents would then
     * be imported as published site content.
     *
     * A 422 alone would not prove the fix: the file could have been read before the
     * failure. So the decoy's sentinel is asserted absent from every byte of the
     * response, no chunk is queued, and no run is logged.
     */
    public function test_prepare_refuses_a_published_row_whose_stored_config_names_a_path(): void
    {
        $decoy = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($decoy, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");
        $id = $this->importers->create([
            'id'            => 'imp-stored-path',
            'name'          => 'Legacy',
            'source_type'   => 'file',
            'source_config' => ['path' => $decoy, 'file_type' => 'csv', 'has_header' => true],
            'field_mapping' => ['title_source' => 'secret', 'secret' => 'post_title'],
            'post_type'     => 'post',
            'unique_field'  => 'id',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        $rendered = (string) json_encode([
            $resp->get_error_code(),
            $resp->get_error_message(),
            $resp->get_error_data(),
        ]);
        unlink($decoy);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_path_not_allowed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'no file content in the response');
        self::assertStringNotContainsString($decoy, $rendered, 'nor the path it was asked to read');
        self::assertNull($this->queue->dequeue($id, 0), 'no chunk may be queued');
        self::assertNull($this->logs->findActiveByImporter($id), 'no run may be logged');
    }

    /**
     * The same row written in the other shape a pre-fix config could hold. The write
     * path is where a JSON string genuinely survives as a string — ImporterRepository
     * stores it verbatim — so this pins the behaviour end to end: whichever shape the
     * row was written in, the run is refused. (FileResolverTest covers the helper's two
     * branches directly.)
     */
    public function test_prepare_refuses_a_stored_config_that_names_a_path_as_a_json_string(): void
    {
        $decoy = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($decoy, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");
        $id = $this->importers->create([
            'id'            => 'imp-stored-string',
            'name'          => 'Legacy',
            'source_type'   => 'file',
            'source_config' => (string) json_encode(['path' => $decoy, 'file_type' => 'csv', 'has_header' => true]),
            'field_mapping' => ['title_source' => 'secret', 'secret' => 'post_title'],
            'post_type'     => 'post',
            'unique_field'  => 'id',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        $rendered = (string) json_encode([
            $resp->get_error_code(),
            $resp->get_error_message(),
            $resp->get_error_data(),
        ]);
        unlink($decoy);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_path_not_allowed', $resp->get_error_code());
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'no file content in the response');
        self::assertStringNotContainsString($decoy, $rendered, 'nor the path it was asked to read');
        self::assertNull($this->queue->dequeue($id, 0), 'no chunk may be queued');
    }

    /**
     * The regression risk: `file_id` is how every legitimate importer names its file, and
     * resolve() turns it into a path at read time. Asserted on the queued records, not
     * only on the status code, so a guard that refused too much could not pass this.
     */
    public function test_prepare_still_runs_a_published_row_with_a_normal_file_id(): void
    {
        $csv = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($csv, "id,name\n1,Alice\n2,Bob\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $csv,
            'type'     => 'text/csv',
            'size'     => filesize($csv) ?: 0,
        ]);
        $id = $this->importers->create([
            'id'            => 'imp-file-id',
            'name'          => 'Normal',
            'source_type'   => 'file',
            'source_config' => ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true],
            'field_mapping' => ['title_source' => 'name', 'name' => 'post_title'],
            'post_type'     => 'post',
            'unique_field'  => 'id',
            'status'        => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        $chunk = $this->queue->dequeue($id, 0);
        unlink($csv);

        self::assertArrayHasKey('log_id', $data);
        self::assertSame(2, $data['total_records']);
        self::assertSame(1, $data['total_chunks']);
        self::assertSame(
            [['id' => '1', 'name' => 'Alice'], ['id' => '2', 'name' => 'Bob']],
            $chunk,
            'the stored file is what was queued for the run',
        );
    }

    public function test_records_reconciliation_summary_in_response(): void
    {
        $payload = json_encode([['name' => 'A', 'sku' => 'a1']]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');

        $GLOBALS['wp_test_posts'][1] = ['ID' => 1, 'post_status' => 'publish', 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][1] = [
            '_flux_importer_id'  => $id,
            '_flux_unique_value' => 'sku=stale',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 1;

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertSame(1, $data['reconciliation']['removed']);
        self::assertSame(0, $data['reconciliation']['restored']);
    }

    public function test_filters_apply_before_chunking(): void
    {
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1', 'status' => 'pub'],
            ['name' => 'B', 'sku' => 'b1', 'status' => 'draft'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->importers->create([
            'id'            => 'imp-filter',
            'name'          => 'X',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/data'],
            'field_mapping' => [
                'title_source' => 'name',
                'sku'          => 'meta_sku',
                'filters'      => [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']],
            ],
            'post_type'    => 'post',
            'unique_field' => 'sku',
            'status'       => 'published',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);
        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertSame(1, $data['total_records']);
    }

    public function test_user_importer_skips_reconciliation(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode([['name' => 'Alice', 'login' => 'alice', 'email' => 'a@example.com']]), 'status' => 200],
        ];

        $this->importers->create([
            'id'            => 'imp-u-skip',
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
            'entity_type'   => 'user',
            'unique_field'  => 'login_id',
            'status'        => 'published',
        ]);

        // Seed a pre-existing user that would be flagged removed if reconciliation ran.
        $GLOBALS['wp_test_users'][99] = ['ID' => 99, 'user_login' => 'orphan'];
        $GLOBALS['wp_test_usermeta'][99] = [
            \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-u-skip',
            \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'login=orphan',
        ];

        $request = new WP_REST_Request('POST', '');
        $request->set_param('id', 'imp-u-skip');

        $response = $this->endpoint->handle($request);
        $data = $response->get_data()['data'];

        self::assertSame(['removed' => 0, 'restored' => 0], $data['reconciliation']);
        // The orphan user is untouched (no 'removed' marker added).
        self::assertSame(['ID' => 99, 'user_login' => 'orphan'], $GLOBALS['wp_test_users'][99]);
    }

    public function test_post_importer_still_runs_reconciliation(): void
    {
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode([['name' => 'A', 'sku' => 'a1']]), 'status' => 200],
        ];

        $this->importers->create([
            'id'            => 'imp-p-recon',
            'name'          => 'Posts',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/posts'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            'entity_type'   => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // Pre-existing post (matches the importer's identity prefix; record list omits its sku).
        $GLOBALS['wp_test_posts'][50] = ['ID' => 50, 'post_status' => 'publish', 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][50] = [
            \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-p-recon',
            \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'sku=orphan',
        ];

        $request = new WP_REST_Request('POST', '');
        $request->set_param('id', 'imp-p-recon');

        $response = $this->endpoint->handle($request);
        $data = $response->get_data()['data'];

        self::assertSame(1, $data['reconciliation']['removed']);
    }

    public function test_chunk_size_comes_from_settings(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['general' => ['chunk_size' => 2]];
        $payload = json_encode([
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
            ['name' => 'D', 'sku' => 'd1'],
            ['name' => 'E', 'sku' => 'e1'],
        ]);
        $GLOBALS['wp_test_http_queue'] = [['body' => $payload, 'status' => 200]];
        $id = $this->publishedApiImporter('https://api.example/data');
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', $id);

        $data = $this->endpoint->handle($req)->get_data()['data'];

        self::assertSame(5, $data['total_records']);
        self::assertSame(3, $data['total_chunks']);
        self::assertCount(2, $this->queue->dequeue($id, 0));
        self::assertCount(1, $this->queue->dequeue($id, 2));
    }

    public function test_reconciliation_off_skips_the_service_for_post_importers(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['reconciliation' => ['enabled' => false]];
        $GLOBALS['wp_test_http_queue'] = [
            ['body' => json_encode([['name' => 'A', 'sku' => 'a1']]), 'status' => 200],
        ];

        $this->importers->create([
            'id'            => 'imp-p-off',
            'name'          => 'Posts',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/posts'],
            'field_mapping' => ['title_source' => 'name', 'sku' => 'meta_sku', 'unique_field' => 'sku'],
            'entity_type'   => 'post',
            'unique_field'  => 'sku',
            'status'        => 'published',
        ]);

        // A post this importer created earlier whose sku is absent from the feed. With
        // reconciliation on it would be marked removed; off, it must be untouched.
        $GLOBALS['wp_test_posts'][50] = ['ID' => 50, 'post_status' => 'publish', 'post_type' => 'post'];
        $GLOBALS['wp_test_postmeta'][50] = [
            \FluxImporter\Destination\PostDestination::META_IMPORTER_ID  => 'imp-p-off',
            \FluxImporter\Destination\PostDestination::META_UNIQUE_VALUE => 'sku=orphan',
        ];

        $request = new WP_REST_Request('POST', '');
        $request->set_param('id', 'imp-p-off');

        $data = $this->endpoint->handle($request)->get_data()['data'];

        self::assertSame(['removed' => 0, 'restored' => 0], $data['reconciliation']);
        self::assertSame('publish', $GLOBALS['wp_test_posts'][50]['post_status']);
    }
}
