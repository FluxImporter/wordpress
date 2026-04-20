<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Endpoints;

use FluxImporter\Api\Endpoints\DetectRecordPathEndpoint;
use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;

final class DetectRecordPathEndpointTest extends TestCase
{
    private FileRepository $files;
    private DetectRecordPathEndpoint $endpoint;
    private string $tmp = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        DetectorRegistry::reset();
        $this->files = new FileRepository($wpdb);

        $reader = new FilesystemReader();
        $json   = new JsonRecordDetector();
        $xml    = new XmlRecordDetector($reader);
        $csv    = new CsvRecordDetector();
        $file   = new FileRecordDetector($xml, $json, $csv, $reader);

        $factory = new DetectorFactory(DetectorRegistry::getInstance(), [
            ApiRecordDetector::class  => fn (): ApiRecordDetector  => new ApiRecordDetector($json),
            XmlRecordDetector::class  => fn (): XmlRecordDetector  => $xml,
            CsvRecordDetector::class  => fn (): CsvRecordDetector  => $csv,
            FileRecordDetector::class => fn (): FileRecordDetector => $file,
        ]);

        $this->endpoint = new DetectRecordPathEndpoint($factory, new FileResolver($this->files));
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_detect_by_file_id_resolves_path_and_routes_to_file_detector(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'det');
        file_put_contents($this->tmp, '<?xml version="1.0"?><r><p><n>1</n></p><p><n>2</n></p></r>');
        $fileId = $this->files->create([
            'name'     => 'x.xml',
            'filename' => 'x.xml',
            'path'     => $this->tmp,
            'type'     => 'application/xml',
            'size'     => 64,
        ]);

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => $fileId, 'file_type' => 'xml']);

        $resp = $this->endpoint->handle($req);
        $candidates = $resp->get_data()['data'];
        self::assertNotEmpty($candidates);
        self::assertSame('/r/p', $candidates[0]['path']);
    }

    public function test_detect_returns_422_when_type_missing(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('config', []);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('type_required', $resp->get_error_code());
    }

    public function test_detect_returns_404_for_unknown_type(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'notreal');
        $req->set_param('config', []);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('unknown_type', $resp->get_error_code());
    }

    public function test_detect_returns_422_when_file_id_unknown(): void
    {
        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_id' => 9999, 'file_type' => 'json']);
        $resp = $this->endpoint->handle($req);
        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
    }
}
