<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers;

use FluxImporter\Sources\Readers\ByteSource;
use FluxImporter\Sources\Readers\CsvReader;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\ReaderInterface;
use FluxImporter\Expressions\JsonValue;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The readers' limits and options (spec S7): 4 MiB per record, 1,000 levels of nesting, the CSV delimiter, BOMs.
 */
final class ReaderLimitsTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_csv_delimiter_is_a_source_option(): void
    {
        $file = $this->file("a;b\n1;\"x;y\"\n");

        self::assertSame(
            [['a' => '1', 'b' => 'x;y']],
            self::values((new CsvReader())->records($file, [], ['delimiter' => ';'])),
        );
        self::assertSame(';', CsvReader::delimiter(['delimiter' => ';']));
        self::assertSame(',', CsvReader::delimiter([]));
        self::assertSame(["\t"], [CsvReader::delimiter(['delimiter' => "\t"])]);
    }

    public function test_a_record_over_4_mib_ends_the_source(): void
    {
        $big = str_repeat('a', ByteSource::MAX_RECORD_BYTES + 10);
        $errors = self::errors(self::reader('jsonl')->records($this->file('{"v":"' . $big . '"}' . "\n"), [], []));

        self::assertCount(1, $errors);
        self::assertTrue($errors[0]->fatal);
        self::assertStringContainsString('larger than 4194304 bytes', $errors[0]->message);

        $xml = '<feed><item><v>' . $big . '</v></item></feed>';
        $errors = self::errors(self::reader('xml')->records($this->file($xml), ['records' => 'feed/item'], []));
        self::assertTrue($errors[0]->fatal);
        self::assertStringContainsString('larger than 4194304 bytes', $errors[0]->message);
    }

    public function test_nesting_over_1000_levels_is_refused(): void
    {
        $deep = str_repeat('[', 1001) . str_repeat(']', 1001);
        $errors = self::errors(self::reader('json')->records($this->file('[' . $deep . ']'), [], []));
        self::assertNotSame([], $errors);

        $ok = str_repeat('[', 900) . str_repeat(']', 900);
        self::assertSame([], self::errors(self::reader('json')->records($this->file('[' . $ok . ']'), [], [])));

        // Above the records, as EmDash's scanner counts: inside a record it only matches tags.
        $xml = '<r>' . str_repeat('<a>', 1000) . '<i/>' . str_repeat('</a>', 1000) . '</r>';
        $errors = self::errors(self::reader('xml')->records($this->file($xml), ['records' => 'r/i'], []));
        self::assertTrue($errors[0]->fatal);
        self::assertStringContainsString('nested deeper than 1000 levels', $errors[0]->message);
    }

    public function test_xml_nesting_inside_a_record_over_1000_levels_fails_that_record_only(): void
    {
        // Contract §1 (Ruling 13): inside a record the cap is per record, so the job goes on.
        $deep = '<i>' . str_repeat('<a>', 1000) . 'x' . str_repeat('</a>', 1000) . '</i>';
        $ok = '<i>' . str_repeat('<a>', 999) . 'y' . str_repeat('</a>', 999) . '</i>';
        $records = iterator_to_array(
            self::reader('xml')->records($this->file('<r>' . $deep . $ok . '<i><v>z</v></i></r>'), ['records' => 'r/i'], []),
            false,
        );

        self::assertCount(3, $records);
        self::assertInstanceOf(ReaderError::class, $records[0]);
        self::assertFalse($records[0]->fatal);
        self::assertSame('invalid_record', $records[0]->code);
        self::assertStringContainsString('nested deeper than 1000 levels', $records[0]->message);
        self::assertNotInstanceOf(ReaderError::class, $records[1]);
        self::assertSame([['v' => 'z']], self::values([$records[2]]));
    }

    public function test_a_record_nested_200000_levels_deep_is_refused_without_crashing(): void
    {
        // The review's probe: 1.34 MB that segfaulted PHP once the record's arrays were freed.
        $deep = '<i>' . str_repeat('<a>', 200000) . str_repeat('</a>', 200000) . '</i>';
        $records = iterator_to_array(
            self::reader('xml')->records($this->file('<r>' . $deep . '</r>'), ['records' => 'r/i'], []),
            false,
        );

        self::assertCount(1, $records);
        self::assertInstanceOf(ReaderError::class, $records[0]);
        self::assertSame('invalid_record', $records[0]->code);
    }

    public function test_utf8_bom_is_skipped_and_utf16_refused_by_the_structured_readers(): void
    {
        $file = $this->file("\xEF\xBB\xBFid\n1\n");
        self::assertSame([['id' => '1']], self::values((new CsvReader())->records($file, [], [])));

        // JSON, JSON Lines and XML refuse UTF-16; EmDash's CSV reader only skips a UTF-8 BOM.
        $errors = self::errors(self::reader('jsonl')->records($this->file("\xFF\xFE{\x00}\x00"), [], []));
        self::assertSame('unsupported_encoding', $errors[0]->code);
    }

    public function test_factory_knows_the_five_formats(): void
    {
        $factory = new ReaderFactory();
        foreach (['csv', 'json', 'jsonl', 'xml', 'xlsx'] as $format) {
            self::assertTrue($factory->has($format));
        }
        self::assertFalse($factory->has('ods'));

        $factory->register('ods', static fn (): ReaderInterface => new CsvReader());
        self::assertInstanceOf(CsvReader::class, $factory->for('ods'));

        $this->expectException(InvalidArgumentException::class);
        $factory->for('yaml');
    }

    private static function reader(string $format): ReaderInterface
    {
        return (new ReaderFactory())->for($format);
    }

    private function file(string $bytes): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'flux-reader-');
        file_put_contents($file, $bytes);
        $this->files[] = $file;

        return $file;
    }

    /**
     * @param  iterable<int, mixed> $records
     * @return list<mixed>
     */
    private static function values(iterable $records): array
    {
        $out = [];
        foreach ($records as $record) {
            self::assertNotInstanceOf(ReaderError::class, $record);
            $out[] = json_decode(JsonValue::encode($record), true);
        }

        return $out;
    }

    /**
     * @param  iterable<int, mixed> $records
     * @return list<ReaderError>
     */
    private static function errors(iterable $records): array
    {
        $out = [];
        foreach ($records as $record) {
            if ($record instanceof ReaderError) {
                $out[] = $record;
            }
        }

        return $out;
    }
}
