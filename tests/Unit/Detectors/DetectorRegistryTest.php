<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\ApiRecordDetector;
use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\DetectorRegistry;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use PHPUnit\Framework\TestCase;

final class DetectorRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    protected function tearDown(): void
    {
        DetectorRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_default_map_contains_api_file_xml_csv(): void
    {
        $map = DetectorRegistry::getInstance()->getDetectors();
        self::assertArrayHasKey('api', $map);
        self::assertArrayHasKey('file', $map);
        self::assertArrayHasKey('xml', $map);
        self::assertArrayHasKey('csv', $map);
        self::assertSame(ApiRecordDetector::class, $map['api']);
        self::assertSame(FileRecordDetector::class, $map['file']);
        self::assertSame(XmlRecordDetector::class, $map['xml']);
        self::assertSame(CsvRecordDetector::class, $map['csv']);
    }

    public function test_filter_can_add_custom_detector(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detectors'] = static fn (array $map): array => array_merge(
            $map,
            ['myformat' => 'Acme\\MyDetector']
        );
        $map = DetectorRegistry::getInstance()->getDetectors();
        self::assertSame('Acme\\MyDetector', $map['myformat']);
    }

    public function test_has_reflects_filter_additions(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/detectors'] = static fn (array $map): array => array_merge(
            $map,
            ['myformat' => 'Acme\\MyDetector']
        );
        self::assertTrue(DetectorRegistry::getInstance()->has('myformat'));
        self::assertFalse(DetectorRegistry::getInstance()->has('unknown'));
    }
}
