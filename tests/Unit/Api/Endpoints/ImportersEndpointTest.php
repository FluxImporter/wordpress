<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\ImportersEndpoint;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\ImporterRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class ImportersEndpointTest extends TestCase
{
    private ImporterRepository $repo;
    private ImportersEndpoint $endpoint;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        SourceRegistry::reset();
        $this->repo = new ImporterRepository($wpdb);
        $this->endpoint = new ImportersEndpoint(
            $this->repo,
            new ImporterValidator(new SourceFactory(), SourceRegistry::getInstance()),
            new FileResolver(new FileRepository($wpdb))
        );
    }

    public function test_register_registers_six_routes(): void
    {
        $GLOBALS['wp_test_calls']['register_rest_route'] = [];
        $this->endpoint->register();
        self::assertGreaterThanOrEqual(6, count($GLOBALS['wp_test_calls']['register_rest_route'] ?? []));
    }

    public function test_create_accepts_name_only_and_returns_draft(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'New Importer');
        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertSame('New Importer', $data['name']);
        self::assertSame('draft', $data['status']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $data['id']);
    }

    public function test_create_returns_400_when_name_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('name_required', $resp->get_error_code());
    }

    public function test_list_returns_all_importers(): void
    {
        $this->repo->create(['id' => 'u1', 'name' => 'A']);
        $this->repo->create(['id' => 'u2', 'name' => 'B']);
        $resp = $this->endpoint->list(new WP_REST_Request('GET', ''));
        self::assertCount(2, $resp->get_data()['data']);
    }

    public function test_get_returns_importer_by_id(): void
    {
        $this->repo->create(['id' => 'u3', 'name' => 'C']);
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'u3');
        $resp = $this->endpoint->get($req);
        self::assertSame('C', $resp->get_data()['data']['name']);
    }

    public function test_get_returns_404_when_missing(): void
    {
        $req = new WP_REST_Request('GET', '');
        $req->set_param('id', 'nope');
        $resp = $this->endpoint->get($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_found', $resp->get_error_code());
    }

    public function test_update_patches_draft_fields(): void
    {
        $this->repo->create(['id' => 'u4', 'name' => 'X']);
        $req = new WP_REST_Request('PUT', '');
        $req->set_param('id', 'u4');
        $req->set_param('name', 'Y');
        $req->set_param('post_type', 'page');
        $resp = $this->endpoint->update($req);
        $data = $resp->get_data()['data'];
        self::assertSame('Y', $data['name']);
        self::assertSame('page', $data['post_type']);
    }

    public function test_delete_removes_row(): void
    {
        $this->repo->create(['id' => 'u5', 'name' => 'D']);
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', 'u5');
        $resp = $this->endpoint->delete($req);
        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find('u5'));
    }

    public function test_publish_returns_422_with_error_map_for_invalid_importer(): void
    {
        $this->repo->create(['id' => 'u6', 'name' => 'Invalid']);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'u6');
        $resp = $this->endpoint->publish($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        $data = $resp->get_error_data();
        self::assertSame(422, $data['status']);
        self::assertArrayHasKey('source_type', $data['errors']);
    }

    public function test_publish_promotes_valid_importer(): void
    {
        $this->repo->create([
            'id'            => 'u7',
            'name'          => 'Ready',
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);
        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'u7');
        $resp = $this->endpoint->publish($req);
        self::assertSame('published', $resp->get_data()['data']['status']);
    }

    /**
     * THE CRITICAL, and the worst of the four: `source_config` is writable, so a `path`
     * sent here is *persisted*. PrepareImportEndpoint later resolves the stored config,
     * FileResolver::resolve() short-circuits on the path, and the engine imports the
     * file's contents as published posts, users or terms. The refusal has to be at the
     * write, and nothing may reach the table.
     */
    public function test_create_refuses_a_source_config_carrying_a_path_and_stores_nothing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Exfiltrator');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['path' => '/etc/SENTINEL-TOPSECRET-9f3a', 'file_type' => 'csv']);

        $resp = $this->endpoint->create($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertArrayHasKey('source_config', $resp->get_error_data()['errors']);
        self::assertSame([], $this->repo->all(), 'no row may be written');
    }

    public function test_update_refuses_a_source_config_carrying_a_path_and_leaves_the_row_alone(): void
    {
        $this->repo->create([
            'id'            => 'p1',
            'name'          => 'Clean',
            'source_type'   => 'file',
            'source_config' => ['file_id' => 7, 'file_type' => 'csv'],
        ]);

        $req = new WP_REST_Request('PATCH', '');
        $req->set_param('id', 'p1');
        $req->set_param('source_config', ['path' => '/etc/SENTINEL-TOPSECRET-9f3a', 'file_type' => 'csv']);

        $resp = $this->endpoint->update($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertSame(
            ['file_id' => 7, 'file_type' => 'csv'],
            $this->repo->find('p1')['source_config'],
            'the stored config is untouched',
        );
    }

    /**
     * ImporterRepository stores a string source_config verbatim and json_decodes it back
     * into an array on the way out, so a path smuggled in as a JSON string would reach
     * the run exactly as an array one would. Both shapes are refused.
     */
    public function test_a_source_config_sent_as_a_json_string_cannot_smuggle_a_path_in(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Smuggler');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', '{"path":"/etc/SENTINEL-TOPSECRET-9f3a","file_type":"csv"}');

        $resp = $this->endpoint->create($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        self::assertSame([], $this->repo->all(), 'no row may be written');
    }

    /**
     * Rows written before this fix can still hold a path, and PrepareImportEndpoint keeps
     * using resolve() on a stored config. Refusing the publish is what stops such a row
     * ever reaching a run.
     */
    public function test_publish_refuses_a_stored_row_that_already_holds_a_path(): void
    {
        $this->repo->create([
            'id'            => 'p2',
            'name'          => 'Legacy',
            'source_type'   => 'file',
            'source_config' => ['path' => '/etc/SENTINEL-TOPSECRET-9f3a', 'file_type' => 'csv'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('id', 'p2');
        $resp = $this->endpoint->publish($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertArrayHasKey('source_config', $resp->get_error_data()['errors']);
        self::assertSame('draft', $this->repo->find('p2')['status'], 'the row stays unpublishable');
    }

    public function test_update_to_published_refuses_a_stored_row_that_already_holds_a_path(): void
    {
        $this->repo->create([
            'id'            => 'p3',
            'name'          => 'Legacy',
            'source_type'   => 'file',
            'source_config' => ['path' => '/etc/SENTINEL-TOPSECRET-9f3a', 'file_type' => 'csv'],
            'field_mapping' => ['title' => 'name'],
            'post_type'     => 'post',
            'unique_field'  => 'sku',
        ]);

        $req = new WP_REST_Request('PATCH', '');
        $req->set_param('id', 'p3');
        $req->set_param('status', 'published');
        $resp = $this->endpoint->update($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('validation_failed', $resp->get_error_code());
        self::assertSame('draft', $this->repo->find('p3')['status'], 'the row stays unpublishable');
    }

    public function test_create_and_update_still_accept_a_file_id_source_config(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Normal');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => 4, 'file_type' => 'csv', 'has_header' => true]);

        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $id = $resp->get_data()['data']['id'];
        self::assertSame(
            ['file_id' => 4, 'file_type' => 'csv', 'has_header' => true],
            $resp->get_data()['data']['source_config'],
        );

        $patch = new WP_REST_Request('PATCH', '');
        $patch->set_param('id', $id);
        $patch->set_param('source_config', ['file_id' => 5, 'file_type' => 'json', 'data_path' => 'products']);
        $updated = $this->endpoint->update($patch);

        self::assertInstanceOf(WP_REST_Response::class, $updated);
        self::assertSame(
            ['file_id' => 5, 'file_type' => 'json', 'data_path' => 'products'],
            $updated->get_data()['data']['source_config'],
            'a record selector inside the payload is not a filesystem path',
        );
    }

    public function test_create_persists_entity_type_when_provided(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Genres');
        $req->set_param('entity_type', 'term');
        $resp = $this->endpoint->create($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertSame('term', $data['entity_type']);
    }

    public function test_create_persists_description(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Products');
        $req->set_param('description', 'Pulls products from the legacy API');
        $resp = $this->endpoint->create($req);

        self::assertSame(
            'Pulls products from the legacy API',
            $resp->get_data()['data']['description'],
        );
    }

    public function test_update_persists_description(): void
    {
        $this->repo->create(['id' => 'u9', 'name' => 'X']);
        $req = new WP_REST_Request('PATCH', '');
        $req->set_param('id', 'u9');
        $req->set_param('description', 'now with a note');
        $resp = $this->endpoint->update($req);

        self::assertSame('now with a note', $resp->get_data()['data']['description']);
    }

    public function test_description_defaults_to_empty_string(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('name', 'Products');
        $resp = $this->endpoint->create($req);

        self::assertSame('', $resp->get_data()['data']['description']);
    }
}
