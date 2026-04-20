<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\FileDeleteEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class FileDeleteEndpointTest extends TestCase
{
    private FileRepository $repo;
    private FileDeleteEndpoint $endpoint;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
        $this->endpoint = new FileDeleteEndpoint($this->repo);
    }

    public function test_delete_removes_row_and_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'del');
        file_put_contents($path, 'x');
        $id = $this->repo->create([
            'name'     => 'x',
            'filename' => 'x',
            'path'     => $path,
            'type'     => 'application/json',
            'size'     => 1,
        ]);

        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);

        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find($id));
        self::assertFileDoesNotExist($path);
    }

    public function test_delete_returns_404_when_missing(): void
    {
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', 9999);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('not_found', $resp->get_error_code());
    }

    public function test_delete_row_even_when_disk_file_already_gone(): void
    {
        $id = $this->repo->create([
            'name'     => 'x',
            'filename' => 'x',
            'path'     => '/nonexistent',
            'type'     => 'application/json',
            'size'     => 1,
        ]);
        $req = new WP_REST_Request('DELETE', '');
        $req->set_param('id', $id);
        $resp = $this->endpoint->handle($req);
        self::assertSame(['deleted' => true], $resp->get_data()['data']);
        self::assertNull($this->repo->find($id));
    }
}
