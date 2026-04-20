<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\CsvRecordDetector;
use FluxImporter\Detectors\FileRecordDetector;
use FluxImporter\Detectors\JsonRecordDetector;
use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class FileRecordDetectorTest extends TestCase
{
    private string $tmp = '';

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_dispatches_to_xml_detector_by_file_type(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents(
            $this->tmp,
            '<?xml version="1.0"?><r><p><n>1</n></p><p><n>2</n></p></r>'
        );
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        $candidates = $detector->detect(['file_type' => 'xml', 'path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('/r/p', $candidates[0]['path']);
    }

    public function test_dispatches_to_json_detector_and_reads_body(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'j');
        file_put_contents($this->tmp, json_encode(['items' => [['id' => 1], ['id' => 2]]]));
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        $candidates = $detector->detect(['file_type' => 'json', 'path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('items', $candidates[0]['path']);
    }

    public function test_dispatches_to_csv_detector_and_returns_empty(): void
    {
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        self::assertSame([], $detector->detect(['file_type' => 'csv', 'path' => '/x']));
    }

    public function test_returns_empty_for_unknown_file_type(): void
    {
        $reader = new FilesystemReader();
        $detector = new FileRecordDetector(
            new XmlRecordDetector($reader),
            new JsonRecordDetector(),
            new CsvRecordDetector(),
            $reader
        );
        self::assertSame([], $detector->detect(['file_type' => 'pdf', 'path' => '/x']));
    }
}
