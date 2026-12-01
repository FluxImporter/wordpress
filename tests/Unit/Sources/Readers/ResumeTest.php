<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\ReaderInterface;
use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A job reads in steps (spec J5): each reader says where the record it just read ends (`position()`), and a read
 * started there (`startOffset`, `startSeq`) gives exactly the records that followed, as EmDash's readers resume.
 */
final class ResumeTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../Fixtures/shared/readers/';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        parent::tearDown();
    }

    /**
     * Every shared reader case whose source reads (not XLSX, which a job converts first), plus files that stress
     * where a record ends.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function sources(): array
    {
        $rows = [];
        foreach (glob(self::DIR . '*.expected.json') ?: [] as $expected) {
            $name = basename($expected, '.expected.json');
            $json = (string) file_get_contents($expected);
            /** @var array<string, mixed> $case */
            $case = JsonValue::decode($json);
            /** @var array<string, mixed> $source */
            $source = $case['source'];
            if ('xlsx' === $source['format']) {
                continue;
            }
            $file = array_values(array_filter(
                glob(self::DIR . $name . '.*') ?: [],
                static fn (string $f): bool => $f !== $expected,
            ))[0];
            $rows[$name] = [(string) file_get_contents($file), $source, []];
        }
        $rows['csv crlf, quoted newlines, bom'] = [
            "\xEF\xBB\xBFsku;name\r\n1;\"a\nb\"\r\n\r\n2;c\r\n3;\"d;e\"",
            ['format' => 'csv'],
            ['delimiter' => ';'],
        ];
        $rows['json scalars and nested'] = [
            "{\"meta\":{\"x\":[1,2]},\"data\":{\"items\":[ 1 , \"two\" ,{\"a\":[3]} ,null,true\n]}}",
            ['format' => 'json', 'records' => 'data.items'],
            [],
        ];
        $rows['jsonl blank lines and no final newline'] = [
            "{\"a\":1}\n\n  \n{\"a\":2}\r\n{\"a\":3}",
            ['format' => 'jsonl'],
            [],
        ];
        $rows['xml self-closing records and comments'] = [
            "<?xml version=\"1.0\"?>\n<feed><meta><item>no</item></meta><items><!-- c --><item id=\"1\"/>"
                . "<item><n>2</n></item>\n<other/><item>3</item></items></feed>",
            ['format' => 'xml', 'records' => 'feed/items/item'],
            [],
        ];

        return $rows;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     */
    #[DataProvider('sources')]
    public function test_a_read_resumes_after_every_record(string $bytes, array $source, array $options): void
    {
        $file = $this->file($bytes);
        $whole = $this->read($file, $source, $options);
        if ([] === $whole['records']) {
            self::assertNotNull($whole['fatal'], 'a case without records fails at once');
            return;
        }

        foreach ($whole['records'] as $i => $record) {
            $at = $record['position'];
            self::assertSame($record['seq'] + 1, $at['seq']);
            $rest = $this->read($file, $source, $options + ['startOffset' => $at['offset'], 'startSeq' => $at['seq']]);
            self::assertSame(
                JsonValue::encode(array_slice($whole['records'], $i + 1)),
                JsonValue::encode($rest['records']),
                sprintf('resumed after seq %d at byte %d', $record['seq'], $at['offset']),
            );
            self::assertSame($whole['fatal'], $rest['fatal']);
        }
    }

    public function test_a_converted_workbook_resumes_as_json_lines(): void
    {
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'sku') . XlsxBuilder::text('B1', 'n') . '</row>';
        foreach ([2, 3, 5] as $r) {
            $rows .= '<row r="' . $r . '">' . XlsxBuilder::text('A' . $r, 'SKU-' . $r) . '<c r="B' . $r . '"><v>' . $r
                . '</v></c></row>';
        }
        $workbook = $this->file(XlsxBuilder::workbook($rows));
        $converted = $this->file('');
        $reader = new XlsxReader();

        $result = $reader->convert($workbook, ['format' => 'xlsx'], $converted);

        self::assertNull($result);
        self::assertSame(['sku', 'n'], $reader->columns());
        self::assertSame(3, $reader->converted());
        $whole = $this->read($converted, ['format' => 'xlsx'], ['converted' => true]);
        self::assertSame(
            '[{"sku":"SKU-2","n":2,"_row":2},{"sku":"SKU-3","n":3,"_row":3},{"sku":"SKU-5","n":5,"_row":5}]',
            JsonValue::encode(array_column($whole['records'], 'value')),
        );
        $at = $whole['records'][0]['position'];
        $rest = $this->read($converted, ['format' => 'xlsx'], [
            'converted' => true,
            'startOffset' => $at['offset'],
            'startSeq' => $at['seq'],
        ]);
        self::assertSame([1, 2], array_column($rest['records'], 'seq'));
    }

    public function test_a_workbook_that_cannot_convert_writes_nothing_and_says_why(): void
    {
        $converted = $this->file('');

        $result = (new XlsxReader())->convert($this->file('not a zip'), ['format' => 'xlsx'], $converted);

        self::assertInstanceOf(ReaderError::class, $result);
        self::assertSame('invalid_source', $result->code);
        self::assertSame(0, (int) filesize($converted));
    }

    /**
     * @param  array<string, mixed> $source
     * @param  array<string, mixed> $options
     * @return array{records: list<array<string, mixed>>, fatal: ?string}
     */
    private function read(string $file, array $source, array $options): array
    {
        $reader = $this->reader((string) $source['format']);
        $records = [];
        $fatal = null;
        foreach ($reader->records($file, $source, $options) as $seq => $value) {
            if ($value instanceof ReaderError && $value->fatal) {
                $fatal = $value->code;
                break;
            }
            $records[] = [
                'seq' => $seq,
                'value' => $value instanceof ReaderError ? ['error' => $value->code] : $value,
                'position' => $reader->position(),
            ];
        }

        return ['records' => $records, 'fatal' => $fatal];
    }

    private function reader(string $format): ReaderInterface
    {
        return (new ReaderFactory())->for($format);
    }

    private function file(string $bytes): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'flux-resume-');
        file_put_contents($file, $bytes);
        $this->files[] = $file;

        return $file;
    }
}
