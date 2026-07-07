<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PreviewMappingEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\MappingPreviewer;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class PreviewMappingEndpointTest extends TestCase
{
    private FileRepository $files;
    private PreviewMappingEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        global $wpdb;
        $wpdb = new \wpdb();
        $this->files = new FileRepository($wpdb);
        $this->endpoint = new PreviewMappingEndpoint(
            new SourceFactory(),
            new FileResolver($this->files),
            new RecordFilter(),
            new MappingPreviewer(new MappingTransforms()),
        );
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_register_registers_preview_mapping_route(): void
    {
        $this->endpoint->register();
        $routes = array_column($GLOBALS['wp_test_calls']['register_rest_route'] ?? [], 'route');
        self::assertContains('/preview-mapping', $routes);
    }

    public function test_handle_returns_mapped_records_from_file_source(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,Alice\n2,Bob\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', [
            'file_id'   => $fileId,
            'file_type' => 'csv',
        ]);
        $req->set_param('mapping', [
            'title_source' => 'name',
            'name' => 'post_title',
            'id'   => 'meta_external_id',
        ]);
        $req->set_param('entity_type', 'post');
        $req->set_param('limit', 3);

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(WP_REST_Response::class, $resp);
        $data = $resp->get_data()['data'];
        self::assertCount(2, $data);
        self::assertSame(['id' => '1', 'name' => 'Alice'], $data[0]['record']);
        self::assertSame('Alice', $data[0]['mapped']['title']);
        self::assertSame(['post_title' => 'Alice'], $data[0]['mapped']['core']);
        self::assertSame(['external_id' => '1'], $data[0]['mapped']['meta']);
        self::assertSame([], $data[0]['mapped']['warnings']);
    }

    public function test_handle_applies_filters_before_mapping(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name,status\n1,A,pub\n2,B,draft\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', [
            'file_id'   => $fileId,
            'file_type' => 'csv',
        ]);
        $req->set_param('filters', [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
        ]);
        $req->set_param('filter_logic', 'AND');
        $req->set_param('mapping', [
            'title_source' => 'name',
            'name' => 'post_title',
        ]);
        $req->set_param('entity_type', 'post');

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(1, $data);
        self::assertSame('A', $data[0]['mapped']['title']);
    }

    public function test_handle_caps_limit_at_ten(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id\n1\n2\n3\n4\n5\n6\n7\n8\n9\n10\n11\n12\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => $fileId, 'file_type' => 'csv']);
        $req->set_param('mapping', ['title_source' => 'id', 'id' => 'post_title']);
        $req->set_param('entity_type', 'post');
        $req->set_param('limit', 999);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(10, $data);
    }

    public function test_handle_returns_422_when_source_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('mapping', ['x' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_mapping_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => 1, 'file_type' => 'csv']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('mapping_required', $resp->get_error_code());
    }

    public function test_handle_returns_422_when_entity_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => 1, 'file_type' => 'csv']);
        $req->set_param('mapping', ['x' => 'post_title']);

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('entity_type_required', $resp->get_error_code());
    }

    public function test_handle_returns_404_when_source_type_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'nope');
        $req->set_param('source_config', []);
        $req->set_param('mapping', ['x' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('unknown_type', $resp->get_error_code());
    }
}
