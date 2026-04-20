<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Integration;

use FluxImporter\Api\Endpoints\DetectRecordPathEndpoint;
use FluxImporter\Api\Endpoints\FileUploadEndpoint;
use FluxImporter\Api\Endpoints\ImportersEndpoint;
use FluxImporter\Api\Endpoints\PreviewRecordsEndpoint;
use FluxImporter\Core\SourceRegistry;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Plugin;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WP_REST_Request;

final class ImporterLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_http_queue'] = [];
        $GLOBALS['wp_test_http_calls'] = [];
        $GLOBALS['wp_test_max_upload_size'] = 2 * 1024 * 1024;
        $GLOBALS['wp_test_upload_override'] = null;

        global $wpdb;
        $wpdb = new \wpdb();
        SourceRegistry::reset();
        DetectorRegistry::reset();

        $ref = new ReflectionClass(Plugin::class);
        $prop = $ref->getProperty('instance');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        $GLOBALS['wp_test_uploads_base'] = sys_get_temp_dir() . '/flux-integ-' . uniqid();
        mkdir($GLOBALS['wp_test_uploads_base']);
    }

    protected function tearDown(): void
    {
        foreach (glob($GLOBALS['wp_test_uploads_base'] . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($GLOBALS['wp_test_uploads_base']);
    }

    public function test_upload_detect_preview_create_publish_round_trip(): void
    {
        $container = Plugin::getInstance()->container();

        $uploadEndpoint    = $container->get(FileUploadEndpoint::class);
        $detectEndpoint    = $container->get(DetectRecordPathEndpoint::class);
        $previewEndpoint   = $container->get(PreviewRecordsEndpoint::class);
        $importersEndpoint = $container->get(ImportersEndpoint::class);

        $fixture = __DIR__ . '/../Fixtures/products.xml';
        $tmp = tempnam(sys_get_temp_dir(), 'int');
        copy($fixture, $tmp);
        $GLOBALS['wp_test_files'] = [
            'file' => [
                'name'     => 'products.xml',
                'tmp_name' => $tmp,
                'error'    => 0,
                'size'     => filesize($fixture),
                'type'     => 'application/xml',
            ],
        ];
        $uploadResp = $uploadEndpoint->handle(new WP_REST_Request('POST', ''));
        $file = $uploadResp->get_data()['data'];
        self::assertIsInt($file['id']);

        $detectReq = new WP_REST_Request('POST', '');
        $detectReq->set_param('type', 'file');
        $detectReq->set_param('config', ['file_id' => $file['id'], 'file_type' => 'xml']);
        $candidates = $detectEndpoint->handle($detectReq)->get_data()['data'];
        self::assertSame('/catalog/product', $candidates[0]['path']);

        $previewReq = new WP_REST_Request('POST', '');
        $previewReq->set_param('type', 'file');
        $previewReq->set_param('config', [
            'file_id'      => $file['id'],
            'file_type'    => 'xml',
            'element_path' => '/catalog/product',
        ]);
        $previewReq->set_param('limit', 3);
        $previewResp = $previewEndpoint->handle($previewReq);
        self::assertCount(3, $previewResp->get_data()['data']);

        $createReq = new WP_REST_Request('POST', '');
        $createReq->set_param('name', 'Products');
        $created = $importersEndpoint->create($createReq)->get_data()['data'];
        self::assertSame('draft', $created['status']);

        $updateReq = new WP_REST_Request('PATCH', '');
        $updateReq->set_param('id', $created['id']);
        $updateReq->set_param('source_type', 'file');
        $updateReq->set_param('source_config', [
            'file_id'      => $file['id'],
            'file_type'    => 'xml',
            'element_path' => '/catalog/product',
        ]);
        $updateReq->set_param('field_mapping', [
            'title'   => 'name',
            'sku'     => 'sku',
            'filters' => [
                ['field' => 'sku', 'operator' => 'starts_with', 'value' => ''],
            ],
        ]);
        $updateReq->set_param('post_type', 'product');
        $updateReq->set_param('unique_field', 'sku');
        $importersEndpoint->update($updateReq);

        $publishReq = new WP_REST_Request('POST', '');
        $publishReq->set_param('id', $created['id']);
        $published = $importersEndpoint->publish($publishReq)->get_data()['data'];
        self::assertSame('published', $published['status']);
    }
}
