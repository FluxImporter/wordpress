<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Xml;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class XmlSourceTest extends TestCase
{
    private function readerReturning(string $content): FilesystemReader
    {
        return new class ($content) extends FilesystemReader {
            public function __construct(private readonly string $content)
            {
            }
            public function read(string $path): string
            {
                return $this->content;
            }
        };
    }

    public function test_implements_source_interface(): void
    {
        $source = new XmlSource(['path' => '/tmp/x'], new XmlProcessor(), new FilesystemReader());
        self::assertInstanceOf(SourceInterface::class, $source);
    }

    public function test_fetch_extracts_records_via_xpath(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id></i><i><id>2</id></i></r>';
        $source = new XmlSource(
            ['path' => '/tmp/x', 'recordPath' => '/r/i'],
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame([['id' => '1'], ['id' => '2']], $source->fetch());
    }

    public function test_validate_false_without_path(): void
    {
        $source = new XmlSource([], new XmlProcessor(), new FilesystemReader());
        self::assertFalse($source->validate());
    }

    public function test_get_metadata_returns_count_and_first_record_fields(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id><name>A</name></i></r>';
        $source = new XmlSource(
            ['path' => '/tmp/x', 'recordPath' => '/r/i'],
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame(['count' => 1, 'fields' => ['id', 'name']], $source->getMetadata());
    }
}
