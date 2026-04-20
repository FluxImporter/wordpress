<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\PreviewRecordsEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class PreviewRecordsEndpointTest extends TestCase
{
    private FileRepository $files;
    private PreviewRecordsEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        global $wpdb;
        $wpdb = new \wpdb();
        $this->files = new FileRepository($wpdb);
        $this->endpoint = new PreviewRecordsEndpoint(
            new SourceFactory(),
            new FileResolver($this->files),
            new RecordFilter()
        );
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_preview_file_source_returns_records(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,a\n2,b\n3,c\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 20,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('limit', 2);

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];
        self::assertCount(2, $data);
        self::assertSame('a', $data[0]['name']);
    }

    public function test_preview_default_limit_is_10(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ['id,n'];
        for ($i = 1; $i <= 20; $i++) {
            $lines[] = "$i,x";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 100,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(10, $data);
    }

    public function test_preview_limit_is_capped_at_100(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ['id,n'];
        for ($i = 1; $i <= 200; $i++) {
            $lines[] = "$i,x";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 1000,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('limit', 500);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(100, $data);
    }

    public function test_preview_returns_422_when_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_preview_returns_422_when_file_id_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => 9999, 'file_type' => 'csv']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
    }

    public function test_preview_applies_filters_before_slice(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        $lines = ['id,status'];
        for ($i = 1; $i <= 5; $i++) {
            $lines[] = "$i,pub";
        }
        for ($i = 6; $i <= 10; $i++) {
            $lines[] = "$i,draft";
        }
        file_put_contents($this->tmp, implode("\n", $lines));
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 100,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('filters', [['field' => 'status', 'operator' => 'equals', 'value' => 'pub']]);
        $req->set_param('limit', 10);

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(5, $data);
        foreach ($data as $row) {
            self::assertSame('pub', $row['status']);
        }
    }

    public function test_preview_filter_logic_or_is_passed_through(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,status\n1,pub\n2,draft\n3,archived\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 100,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);
        $req->set_param('filters', [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'pub'],
            ['field' => 'status', 'operator' => 'equals', 'value' => 'archived'],
        ]);
        $req->set_param('filter_logic', 'OR');

        $data = $this->endpoint->handle($req)->get_data()['data'];
        self::assertCount(2, $data);
    }
}
