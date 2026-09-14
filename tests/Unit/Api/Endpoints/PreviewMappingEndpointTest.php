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

    /**
     * THE CRITICAL. `path` is a filesystem path, and the only thing entitled to produce
     * one is FileResolver translating a stored file_id. A request that names one reads
     * any file the web server can read and hands the bytes back twice over — once as the
     * raw record, once mapped onto the destination.
     *
     * A 422 alone would not prove the fix, so the decoy's sentinel is asserted absent
     * from every byte of the rendered error, and so is the path it was asked to read.
     */
    public function test_preview_mapping_refuses_a_client_supplied_path_and_returns_no_file_contents(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['path' => $this->tmp, 'file_type' => 'csv']);
        $req->set_param('mapping', ['title_source' => 'secret', 'secret' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        $rendered = (string) json_encode([
            $resp->get_error_code(),
            $resp->get_error_message(),
            $resp->get_error_data(),
        ]);
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'no file content in the response');
        self::assertStringNotContainsString($this->tmp, $rendered, 'nor the path it was asked to read');
    }

    /**
     * The path is dropped before the source type is chosen, so the `csv` and `xml` types
     * SourceFactory still registers, which read `path` directly, are no way around it.
     */
    public function test_no_source_type_turns_a_client_supplied_path_into_a_mapped_preview(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        foreach (['file', 'csv', 'xml'] as $type) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('source_type', $type);
            $req->set_param('source_config', ['path' => $this->tmp, 'file_type' => 'csv']);
            $req->set_param('mapping', ['title_source' => 'secret', 'secret' => 'post_title']);
            $req->set_param('entity_type', 'post');

            $resp = $this->endpoint->handle($req);

            self::assertInstanceOf(\WP_Error::class, $resp, "{$type} must not succeed");
            self::assertSame(422, $resp->get_error_data()['status'], "{$type} must be a 422");
            $rendered = (string) json_encode([$resp->get_error_message(), $resp->get_error_data()]);
            self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, "{$type} leaked the decoy");
        }
    }

    public function test_preview_mapping_ignores_a_path_sent_alongside_a_valid_file_id(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,Alice\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);
        $decoy = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($decoy, "id,name\n1,SENTINEL-TOPSECRET-9f3a\n");

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['path' => $decoy, 'file_id' => $fileId, 'file_type' => 'csv']);
        $req->set_param('mapping', ['title_source' => 'name', 'name' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);
        $rendered = (string) json_encode($resp->get_data());
        unlink($decoy);

        self::assertStringContainsString('Alice', $rendered, 'the stored file is what was read');
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'the request path was never read');
    }

    public function test_preview_mapping_returns_an_error_when_the_stored_file_is_gone(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,Alice\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'mime'     => 'text/csv',
            'size'     => filesize($this->tmp) ?: 0,
        ]);
        unlink($this->tmp);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => $fileId, 'file_type' => 'csv']);
        $req->set_param('mapping', ['title_source' => 'name', 'name' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertSame('That source could not be read.', $resp->get_error_message());
        self::assertStringNotContainsString($this->tmp, $resp->get_error_message());
    }

    public function test_preview_mapping_returns_an_error_on_a_ragged_csv_instead_of_a_fatal(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "a,b\n1,2,3\n");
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
        $req->set_param('mapping', ['title_source' => 'a', 'a' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame('That source could not be read.', $resp->get_error_message());
        self::assertStringNotContainsString($this->tmp, $resp->get_error_message());
    }

    public function test_preview_mapping_returns_an_error_on_malformed_json(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'json');
        file_put_contents($this->tmp, '{not valid json');
        $fileId = $this->files->create([
            'name'     => 'x.json',
            'filename' => 'x.json',
            'path'     => $this->tmp,
            'mime'     => 'application/json',
            'size'     => filesize($this->tmp) ?: 0,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('source_type', 'file');
        $req->set_param('source_config', ['file_id' => $fileId, 'file_type' => 'json']);
        $req->set_param('mapping', ['title_source' => 'a', 'a' => 'post_title']);
        $req->set_param('entity_type', 'post');

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertStringNotContainsString($this->tmp, $resp->get_error_message());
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
