<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FileUploadEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FileUploadEndpointTest extends TestCase
{
    private FileRepository $repo;
    private FileUploadEndpoint $endpoint;
    private string $uploadDir = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->endpoint = new FileUploadEndpoint($this->repo);

        $this->uploadDir = sys_get_temp_dir() . '/flux-b2-' . uniqid();
        mkdir($this->uploadDir);
        $GLOBALS['wp_test_uploads_base'] = $this->uploadDir;
        $GLOBALS['wp_test_max_upload_size'] = 2 * 1024 * 1024;
        $GLOBALS['wp_test_upload_override'] = null;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->uploadDir);
    }

    /**
     * @return array{name:string,tmp_name:string,error:int,size:int,type:string}
     */
    private function fixtureFile(string $name, string $contents, string $mime): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmp, $contents);
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($contents), 'type' => $mime];
    }

    public function test_upload_stores_file_and_returns_row(): void
    {
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];

        $resp = $this->endpoint->handle($req);
        $data = $resp->get_data()['data'];

        self::assertSame('records.json', $data['name']);
        self::assertStringEndsWith('.json', $data['filename']);
        self::assertFileExists($data['path']);
        self::assertGreaterThan(0, $data['id']);
    }

    public function test_upload_accepts_xlsx_and_json_lines(): void
    {
        foreach (['books.xlsx' => "PK\x03\x04", 'feed.jsonl' => "{\"a\":1}\n", 'feed.ndjson' => "{\"a\":1}\n"] as $name => $bytes) {
            $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile($name, $bytes, 'application/octet-stream')];

            $resp = $this->endpoint->handle(new WP_REST_Request('POST', ''));

            self::assertNotInstanceOf(\WP_Error::class, $resp, $name);
            self::assertSame($name, $resp->get_data()['data']['name']);
        }
    }

    public function test_upload_rejects_disallowed_mime(): void
    {
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('virus.exe', 'MZ...', 'application/x-msdownload')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('invalid_type', $resp->get_error_code());
    }

    public function test_upload_rejects_oversize_file(): void
    {
        $GLOBALS['wp_test_max_upload_size'] = 4;
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_too_large', $resp->get_error_code());
    }

    public function test_upload_rejects_missing_file(): void
    {
        $GLOBALS['wp_test_files'] = [];
        $req = new WP_REST_Request('POST', '');
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_missing', $resp->get_error_code());
    }

    public function test_upload_rejects_when_wp_handle_upload_errors(): void
    {
        $GLOBALS['wp_test_upload_override'] = ['error' => 'move failed'];
        $req = new WP_REST_Request('POST', '');
        $GLOBALS['wp_test_files'] = ['file' => $this->fixtureFile('records.json', '{"a":1}', 'application/json')];
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('upload_failed', $resp->get_error_code());
    }
}
