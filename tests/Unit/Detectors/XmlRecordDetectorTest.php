<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\XmlRecordDetector;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class XmlRecordDetectorTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = tempnam(sys_get_temp_dir(), 'xml');
    }

    protected function tearDown(): void
    {
        if ('' !== $this->tmp && file_exists($this->tmp)) {
            unlink($this->tmp);
        }
    }

    public function test_detect_finds_root_repeating_element(): void
    {
        file_put_contents($this->tmp, <<<'XML'
<?xml version="1.0"?>
<root>
  <product><id>1</id><name>a</name></product>
  <product><id>2</id><name>b</name></product>
</root>
XML);
        $candidates = (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]);
        self::assertNotEmpty($candidates);
        self::assertSame('/root/product', $candidates[0]['path']);
        self::assertSame(2, $candidates[0]['sample_count']);
        self::assertSame(['id', 'name'], $candidates[0]['sample_keys']);
    }

    public function test_detect_ranks_by_sample_count(): void
    {
        file_put_contents($this->tmp, <<<'XML'
<?xml version="1.0"?>
<root>
  <categories>
    <cat><name>a</name></cat>
    <cat><name>b</name></cat>
  </categories>
  <products>
    <product><id>1</id></product>
    <product><id>2</id></product>
    <product><id>3</id></product>
  </products>
</root>
XML);
        $candidates = (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]);
        self::assertSame('/root/products/product', $candidates[0]['path']);
        self::assertSame(3, $candidates[0]['sample_count']);
    }

    public function test_detect_returns_empty_when_path_missing(): void
    {
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect([]));
    }

    public function test_detect_returns_empty_when_xml_invalid(): void
    {
        file_put_contents($this->tmp, '<not valid>');
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]));
    }

    public function test_detect_ignores_single_element(): void
    {
        file_put_contents($this->tmp, '<?xml version="1.0"?><root><only><id>1</id></only></root>');
        self::assertSame([], (new XmlRecordDetector(new FilesystemReader()))->detect(['path' => $this->tmp]));
    }
}
