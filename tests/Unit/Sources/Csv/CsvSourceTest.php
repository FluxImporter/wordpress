<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Csv;

use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Utils\FilesystemReader;
use PHPUnit\Framework\TestCase;

final class CsvSourceTest extends TestCase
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
        self::assertInstanceOf(SourceInterface::class, new CsvSource(['path' => '/tmp/x'], new FilesystemReader()));
    }

    public function test_fetch_returns_records_keyed_by_header_row(): void
    {
        $csv = "id,name\n1,Alpha\n2,Beta\n";
        $source = new CsvSource(['path' => '/tmp/x'], $this->readerReturning($csv));

        $records = $source->fetch();
        self::assertSame([
            ['id' => '1', 'name' => 'Alpha'],
            ['id' => '2', 'name' => 'Beta'],
        ], $records);
    }

    public function test_fetch_honours_custom_delimiter(): void
    {
        $csv = "id;name\n1;Alpha\n";
        $source = new CsvSource(
            ['path' => '/tmp/x', 'delimiter' => ';'],
            $this->readerReturning($csv)
        );

        self::assertSame([['id' => '1', 'name' => 'Alpha']], $source->fetch());
    }

    public function test_fetch_uses_numeric_keys_when_no_header(): void
    {
        $csv = "1,Alpha\n2,Beta\n";
        $source = new CsvSource(
            ['path' => '/tmp/x', 'has_header' => false],
            $this->readerReturning($csv)
        );

        self::assertSame([
            [0 => '1', 1 => 'Alpha'],
            [0 => '2', 1 => 'Beta'],
        ], $source->fetch());
    }

    public function test_validate_false_when_path_missing(): void
    {
        self::assertFalse((new CsvSource([], new FilesystemReader()))->validate());
    }

    public function test_get_metadata_returns_row_and_field_counts(): void
    {
        $csv = "id,name\n1,Alpha\n2,Beta\n";
        $source = new CsvSource(['path' => '/tmp/x'], $this->readerReturning($csv));

        $meta = $source->getMetadata();
        self::assertSame(2, $meta['count']);
        self::assertSame(['id', 'name'], $meta['fields']);
    }
}
