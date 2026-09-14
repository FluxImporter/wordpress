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
use FluxImporter\Detectors\RecordPathDetectorInterface;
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

    /**
     * THE CRITICAL. `path` is a filesystem path, and the only thing entitled to produce
     * one is FileResolver translating a stored file_id. A request that names one probes
     * any file the web server can read and hands its shape — the record keys included —
     * straight back in the response.
     *
     * A 422 alone would not prove the fix, so the decoy's sentinel key is asserted
     * absent from every byte of the rendered response, and so is the path.
     */
    public function test_detect_refuses_a_client_supplied_path_and_returns_no_file_shape(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, (string) json_encode([
            'rows' => [['SENTINEL-TOPSECRET-9f3a' => 1], ['SENTINEL-TOPSECRET-9f3a' => 2]],
        ]));

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['path' => $this->tmp, 'file_type' => 'json']);

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('file_resolution_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        $rendered = (string) json_encode([
            $resp->get_error_code(),
            $resp->get_error_message(),
            $resp->get_error_data(),
        ]);
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'no file shape in the response');
        self::assertStringNotContainsString($this->tmp, $rendered, 'nor the path it was asked to read');
    }

    /**
     * The path is dropped before the detector type is chosen, so the `xml` and `csv`
     * detectors — which read `path` directly — are no way around the refusal.
     */
    public function test_no_detector_type_turns_a_client_supplied_path_into_a_report(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($this->tmp, '<?xml version="1.0"?><r><p><SENTINELTOPSECRET9f3a>1</SENTINELTOPSECRET9f3a>'
            . '</p><p><SENTINELTOPSECRET9f3a>2</SENTINELTOPSECRET9f3a></p></r>');

        foreach (['file', 'xml', 'csv'] as $type) {
            $req = new WP_REST_Request('POST', '');
            $req->set_param('type', $type);
            $req->set_param('config', ['path' => $this->tmp, 'file_type' => 'xml']);

            $resp = $this->endpoint->handle($req);

            self::assertInstanceOf(\WP_Error::class, $resp, "{$type} must not succeed");
            self::assertSame(422, $resp->get_error_data()['status'], "{$type} must be a 422");
            $rendered = (string) json_encode([$resp->get_error_message(), $resp->get_error_data()]);
            self::assertStringNotContainsString('SENTINELTOPSECRET9f3a', $rendered, "{$type} leaked the decoy");
        }
    }

    public function test_detect_ignores_a_path_sent_alongside_a_valid_file_id(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'det');
        file_put_contents($this->tmp, (string) json_encode([
            'products' => [['sku' => 'A1'], ['sku' => 'A2']],
        ]));
        $fileId = $this->files->create([
            'name'     => 'x.json',
            'filename' => 'x.json',
            'path'     => $this->tmp,
            'type'     => 'application/json',
            'size'     => 64,
        ]);
        $decoy = tempnam(sys_get_temp_dir(), 'decoy');
        file_put_contents($decoy, (string) json_encode([
            'rows' => [['SENTINEL-TOPSECRET-9f3a' => 1], ['SENTINEL-TOPSECRET-9f3a' => 2]],
        ]));

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['path' => $decoy, 'file_id' => $fileId, 'file_type' => 'json']);

        $resp = $this->endpoint->handle($req);
        $rendered = (string) json_encode($resp->get_data());
        unlink($decoy);

        self::assertStringContainsString('sku', $rendered, 'the stored file is what was read');
        self::assertStringNotContainsString('SENTINEL-TOPSECRET-9f3a', $rendered, 'the request path was never read');
    }

    /**
     * The file detectors swallow their own read failures today, but the route calls
     * whatever detector the `flux_importer/detectors` filter resolves and an ApiRecordDetector
     * reaches the network, so the widening is what keeps a throw from becoming a 500 that
     * prints an absolute path under WP_DEBUG.
     */
    public function test_detect_returns_an_error_without_the_server_path_when_the_detector_throws(): void
    {
        $thrower = new class implements RecordPathDetectorInterface {
            /** @param array<string, mixed> $config */
            public function detect(array $config): array
            {
                throw new \RuntimeException('Unable to read file: /secret/decoy.csv');
            }
        };
        $GLOBALS['wp_test_filters']['flux_importer/detector_class'] =
            static fn (): RecordPathDetectorInterface => $thrower;

        $req = new WP_REST_Request('POST', '');
        $req->set_param('type', 'file');
        $req->set_param('config', ['file_type' => 'json']);

        $resp = $this->endpoint->handle($req);

        self::assertInstanceOf(\WP_Error::class, $resp);
        self::assertSame('source_read_failed', $resp->get_error_code());
        self::assertSame(422, $resp->get_error_data()['status']);
        self::assertSame('That source could not be read.', $resp->get_error_message());
        self::assertStringNotContainsString('/secret/decoy.csv', $resp->get_error_message());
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
