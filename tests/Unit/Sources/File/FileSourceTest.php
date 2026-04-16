<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\File;

use FluxImporter\Api\Services\JsonProcessor;
use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class FileSourceTest extends TestCase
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

    public function test_json_file_returns_records_from_dot_path(): void
    {
        $json = '{"data":{"items":[{"id":1},{"id":2}]}}';
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'json', 'dataPath' => 'data.items'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($json)
        );

        self::assertSame([['id' => 1], ['id' => 2]], $source->fetch());
    }

    public function test_xml_file_uses_recordPath(): void
    {
        $xml = '<?xml version="1.0"?><r><i><id>1</id></i></r>';
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'xml', 'recordPath' => '/r/i'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($xml)
        );

        self::assertSame([['id' => '1']], $source->fetch());
    }

    public function test_csv_file_uses_header_row(): void
    {
        $csv = "id,name\n1,A\n";
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'csv'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning($csv)
        );

        self::assertSame([['id' => '1', 'name' => 'A']], $source->fetch());
    }

    public function test_unknown_file_type_returns_empty(): void
    {
        $source = new FileSource(
            ['path' => '/tmp/x', 'file_type' => 'pdf'],
            new JsonProcessor(),
            new XmlProcessor(),
            $this->readerReturning('ignored')
        );

        self::assertSame([], $source->fetch());
        self::assertFalse($source->validate());
    }
}
