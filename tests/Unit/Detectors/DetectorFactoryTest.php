<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Core\Exceptions\DetectorFactoryException;
use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\RecordPathDetectorInterface;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class DetectorFactoryTest extends TestCase
{
    private DetectorFactory $factory;

    protected function setUp(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];

        $reader = new FilesystemReader();
        $json   = new JsonRecordDetector();
        $xml    = new XmlRecordDetector($reader);
        $csv    = new CsvRecordDetector();

        $this->factory = new DetectorFactory(
            DetectorRegistry::getInstance(),
            [
                ApiRecordDetector::class  => fn (): ApiRecordDetector  => new ApiRecordDetector($json),
                XmlRecordDetector::class  => fn (): XmlRecordDetector  => $xml,
                CsvRecordDetector::class  => fn (): CsvRecordDetector  => $csv,
                FileRecordDetector::class => fn (): FileRecordDetector => new FileRecordDetector($xml, $json, $csv, $reader),
            ]
        );
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_create_returns_xml_detector_for_xml_type(): void
    {
        $detector = $this->factory->create('xml', ['path' => '/tmp/x.xml']);
        self::assertInstanceOf(XmlRecordDetector::class, $detector);
    }

    public function test_create_returns_file_detector_for_file_type(): void
    {
        $detector = $this->factory->create('file', ['file_type' => 'json', 'path' => '/tmp/x.json']);
        self::assertInstanceOf(FileRecordDetector::class, $detector);
    }

    public function test_create_throws_for_unknown_type(): void
    {
        $this->expectException(DetectorFactoryException::class);
        $this->factory->create('notreal', []);
    }

    public function test_detector_class_filter_overrides_resolution(): void
    {
        $custom = new class () implements RecordPathDetectorInterface {
            public function detect(array $config): array
            {
                return [];
            }
        };
        $GLOBALS['wp_test_filters']['flux_importer/detector_class'] = static function (string $class, string $type, array $config) use ($custom): string|object {
            return 'xml' === $type ? $custom : $class;
        };
        $detector = $this->factory->create('xml', []);
        self::assertSame($custom, $detector);
    }

    public function test_create_throws_when_filter_returns_non_detector(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detector_class'] = static fn (): string => 'stdClass';
        $this->expectException(DetectorFactoryException::class);
        $this->factory->create('xml', []);
    }
}
