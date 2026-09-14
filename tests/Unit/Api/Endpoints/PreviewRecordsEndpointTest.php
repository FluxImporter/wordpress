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

    /**
     * THE CRITICAL. `path` is a filesystem path, and the only thing entitled to produce
     * one is FileResolver translating a stored file_id. A request that names one reads
     * any file the web server can read and hands the bytes straight back in the
     * response — `manage_options` is not an answer, because a multisite site
     * administrator holds it without being a super admin.
     *
     * A 422 alone would not prove the fix: the file could have been read before the
     * failure. So the decoy's sentinel is asserted absent from every byte of the
     * rendered error, and so is the path it was asked to read.
     */
    public function test_preview_refuses_a_client_supplied_path_and_returns_no_file_contents(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['path' => $this->tmp, 'file_type' => 'csv', 'has_header' => true]);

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
     * The path is dropped before the source type is chosen, so no type — including the
     * `csv` and `xml` types SourceFactory still registers, which read `path` directly —
     * is a way around the refusal the `file` type gets.
     */
    public function test_no_source_type_turns_a_client_supplied_path_into_records(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        foreach (['file', 'csv', 'xml'] as $type) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('type', $type);
            $req->set_param('config', ['path' => $this->tmp, 'file_type' => 'csv', 'has_header' => true]);

            $resp = $this->endpoint->handle($req);

            self::assertInstanceOf(\WP_Error::class, $resp, "{$type} must not succeed");
            self::assertSame(422, $resp->get_error_data()['status'], "{$type} must be a 422");
            $rendered = (string) json_encode([$resp->get_error_message(), $resp->get_error_data()]);
            self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, "{$type} leaked the decoy");
        }
    }

    public function test_preview_ignores_a_path_sent_alongside_a_valid_file_id(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($this->tmp, "id,name\n1,a\n");
        $fileId = $this->files->create([
            'name'     => 'x.csv',
            'filename' => 'x.csv',
            'path'     => $this->tmp,
            'type'     => 'text/csv',
            'size'     => 20,
        ]);
        $decoy = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($decoy, "id,secret\n1,SENTINEL-TOPSECRET-9f3a\n");

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', [
            'path'       => $decoy,
            'file_id'    => $fileId,
            'file_type'  => 'csv',
            'has_header' => true,
        ]);

        $resp = $this->endpoint->handle($req);
        $rendered = (string) json_encode($resp->get_data());
        unlink($decoy);

        self::assertStringContainsString('"name":"a"', $rendered, 'the stored file is what was read');
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'the request path was never read');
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

    /**
     * @return array{0: int, 1: string} The stored file_id and the absolute path behind it.
     */
    private function storedFile(string $contents, string $type = 'text/csv'): array
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'flux');
        file_put_contents($this->tmp, $contents);
        $fileId = $this->files->create([
            'name'     => 'x',
            'filename' => basename($this->tmp),
            'path'     => $this->tmp,
            'type'     => $type,
            'size'     => strlen($contents),
        ]);
        return [$fileId, $this->tmp];
    }

    public function test_preview_returns_an_error_without_the_server_path_when_the_stored_file_is_gone(): void
    {
        [$fileId, $path] = $this->storedFile("id,name\n1,a\n");
        unlink($path);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertSame('That source could not be read.', $resp->get_error_message());
        self::assertStringNotContainsString($path, $resp->get_error_message());
    }

    /**
     * CsvSource pads a short row, but array_pad() never truncates: a row with more
     * columns than its header makes array_combine() throw a ValueError — an Error, not
     * an Exception, which escaped every catch here and became a WP fatal carrying the
     * absolute path under WP_DEBUG. Ragged CSVs are ordinary.
     */
    public function test_preview_returns_an_error_on_a_ragged_csv_instead_of_a_fatal(): void
    {
        [$fileId, $path] = $this->storedFile("a,b\n1,2,3\n");

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'csv', 'has_header' => true]);

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertSame('That source could not be read.', $resp->get_error_message());
        self::assertStringNotContainsString($path, $resp->get_error_message());
    }

    public function test_preview_returns_an_error_on_malformed_json(): void
    {
        [$fileId, $path] = $this->storedFile('{not valid json', 'application/json');

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'json']);

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertStringNotContainsString($path, $resp->get_error_message());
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
