<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The XLSX reader beyond the shared cases: both inflaters, the size limits, and XML that must never load anything.
 */
final class XlsxReaderTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../Fixtures/shared/readers/';
    private const MIB = 1048576;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function test_the_factory_reads_xlsx(): void
    {
        self::assertInstanceOf(XlsxReader::class, (new ReaderFactory())->for('xlsx'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fixtures(): array
    {
        $rows = [];
        foreach (glob(self::DIR . 'xlsx-*.xlsx') ?: [] as $file) {
            $rows[basename($file, '.xlsx')] = [$file];
        }

        return $rows;
    }

    /**
     * Without ext-zip the plugin inflates parts with zlib (spec X3; the plan named PclZip, which can't cap a part
     * while inflating it). Every shared workbook reads the same, and so does one deflated by zlib with dynamic codes.
     */
    #[DataProvider('fixtures')]
    public function test_reads_without_ext_zip_through_zlib(string $file): void
    {
        $json = file_get_contents(substr($file, 0, -5) . '.expected.json');
        self::assertIsString($json);
        /** @var array<string, mixed> $expected */
        $expected = JsonValue::decode($json);
        /** @var array<string, mixed> $source */
        $source = $expected['source'];

        $reader = new XlsxReader(null, null, false);
        $read = $this->read($reader, $file, $source);
        if (array_key_exists('error', $expected)) {
            self::assertSame($expected['error']['code'], $read['error'] ?? null);
            return;
        }
        self::assertSame(JsonValue::encode($expected['records']), JsonValue::encode($read['records']));
        self::assertSame($expected['columns'], $reader->columns());
        self::assertSame($expected['warnings'], $reader->warnings());
    }

    public function test_both_inflaters_read_a_workbook_deflated_with_dynamic_codes(): void
    {
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'sku') . XlsxBuilder::text('B1', 'n') . '</row>';
        for ($r = 2; $r <= 400; ++$r) {
            $rows .= '<row r="' . $r . '">' . XlsxBuilder::text('A' . $r, 'SKU-' . $r) . '<c r="B' . $r . '"><v>' . $r
                . '.5</v></c></row>';
        }
        $file = $this->file(XlsxBuilder::workbook($rows));

        $zip = $this->read(new XlsxReader(null, null, true), $file);
        $zlib = $this->read(new XlsxReader(null, null, false), $file);
        self::assertSame(JsonValue::encode($zip), JsonValue::encode($zlib));
        self::assertCount(399, $zip['records']);
        self::assertSame(['sku' => 'SKU-400', 'n' => 400.5, '_row' => 400], $zip['records'][398]['value']);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function inflaters(): array
    {
        return ['ZipArchive' => [true], 'zlib' => [false]];
    }

    /**
     * A part over 100 MiB is refused from the directory; a part whose header lies is stopped while it inflates,
     * once more bytes arrive than it declared, without holding them.
     */
    #[DataProvider('inflaters')]
    public function test_refuses_part_over_100_mib(bool $zipArchive): void
    {
        $entries = XlsxBuilder::entries('<row r="1">' . XlsxBuilder::text('A1', 'a') . '</row>');
        $entries[3]['declaredSize'] = 100 * self::MIB + 1;
        $read = $this->read(new XlsxReader(null, null, $zipArchive), $this->file(XlsxBuilder::zip($entries)));
        self::assertSame('invalid_source', $read['error'] ?? null);
        self::assertStringContainsString('larger than 104857600 bytes', (string) $read['message']);

        // 101 MiB of rows inside a part that declares 1 MiB: 200 times the compressed size isn't exceeded.
        $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 9]);
        self::assertNotFalse($deflate);
        $head = '<?xml version="1.0"?><worksheet xmlns="' . XlsxBuilder::MAIN . '"><sheetData><row r="1">'
            . XlsxBuilder::text('A1', 'a') . '</row>';
        $body = (string) deflate_add($deflate, $head, ZLIB_NO_FLUSH);
        $crc = hash_init('crc32b');
        hash_update($crc, $head);
        $block = str_repeat('<row/>', 174763);
        for ($i = 0; $i < 101; ++$i) {
            $body .= (string) deflate_add($deflate, $block, ZLIB_NO_FLUSH);
            hash_update($crc, $block);
        }
        $body .= (string) deflate_add($deflate, '', ZLIB_FINISH);
        $entries[3] = [
            'name' => 'xl/worksheets/sheet1.xml',
            'body' => $body,
            'crc' => (int) hexdec(hash_final($crc)),
            'size' => self::MIB,
        ];
        self::assertGreaterThanOrEqual(self::MIB, 200 * strlen($body));

        $file = $this->file(XlsxBuilder::zip($entries));
        $read = $this->read(new XlsxReader(null, null, $zipArchive), $file);
        self::assertSame('invalid_source', $read['error'] ?? null);
        self::assertStringContainsString('larger than it declares', (string) $read['message']);

        // The peak is measured in a fresh process: on PHP 8.1 there is no memory_reset_peak_usage(), and this
        // process's peak depends on which tests ran before.
        $script = $this->file('<?php require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . '$before = memory_get_usage();'
            . '$reader = new FluxImporter\Sources\Readers\XlsxReader(null, PHP_INT_MAX, '
            . var_export($zipArchive, true) . ');'
            . 'foreach ($reader->records(' . var_export($file, true) . ', ["format" => "xlsx"], []) as $r) {}'
            . 'echo json_encode(["peak" => memory_get_peak_usage() - $before, "code" => $r->code ?? null]);');
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=256M ' . escapeshellarg($script));
        $measured = json_decode((string) $out, true);
        self::assertIsArray($measured, (string) $out);
        self::assertSame('invalid_source', $measured['code']);
        self::assertLessThan(16 * self::MIB, $measured['peak']);
    }

    /**
     * Workbook-level lists are capped (spec X11): past a cap a small file would otherwise exhaust PHP's memory. Each
     * case names the entry it adds to, the items already there, the item, the cap and the refusal.
     *
     * @return array<string, array{0: int, 1: int, 2: string, 3: int, 4: string}>
     */
    public static function listCaps(): array
    {
        return [
            'cell styles' => [4, 1, '<xf numFmtId="0"/>', 65536, 'cell styles'],
            'number formats' => [4, 0, '<numFmt numFmtId="%d" formatCode="0.0"/>', 65536, 'custom number formats'],
            'sheets' => [1, 1, '<sheet name="S%d" sheetId="%d" r:id="rId1"/>', 65536, 'sheets'],
            'relationships' => [
                2,
                2,
                '<Relationship Id="rX%d" Type="x/other" Target="o%d.xml"/>',
                131072,
                'relationships',
            ],
        ];
    }

    #[DataProvider('listCaps')]
    public function test_workbook_lists_past_their_caps_are_invalid_source(
        int $entry,
        int $present,
        string $item,
        int $cap,
        string $what
    ): void {
        $refusal = sprintf('The workbook has more than %s %s', number_format($cap), $what);
        foreach ([$cap - $present => null, $cap - $present + 1 => $refusal] as $count => $expected) {
            $items = '';
            for ($i = 0; $i < $count; ++$i) {
                $items .= sprintf($item, $i + 200, $i + 200);
            }
            $entries = XlsxBuilder::entries('<row r="1">' . XlsxBuilder::text('A1', 'a') . '</row>'
                . '<row r="2">' . XlsxBuilder::text('A2', 'b') . '</row>');
            $data = (string) $entries[$entry]['data'];
            $entries[$entry]['data'] = match (true) {
                str_starts_with($item, '<sheet ') => str_replace('</sheets>', $items . '</sheets>', $data),
                str_starts_with($item, '<Rel') => str_replace('</Relationships>', $items . '</Relationships>', $data),
                str_starts_with($item, '<xf') => str_replace('</cellXfs>', $items . '</cellXfs>', $data),
                default => str_replace('<cellXfs', '<numFmts>' . $items . '</numFmts><cellXfs', $data),
            };
            $entries[$entry]['method'] = 0;
            $read = $this->read(new XlsxReader(64 * self::MIB, null, false), $this->file(XlsxBuilder::zip($entries)));

            self::assertSame($expected, $read['message'] ?? null, $count . ' ' . $what);
            if (null !== $expected) {
                self::assertSame('invalid_source', $read['error']);
            }
        }
    }

    /**
     * A template that was never saved may hold `2.0` or `3e0`, which the validator accepts as whole numbers.
     */
    public function test_whole_number_floats_choose_the_sheet_and_header_row(): void
    {
        foreach (
            [
                'xlsx-sheet-number' => ['format' => 'xlsx', 'sheet' => 2.0],
                'xlsx-header-row-3' => ['format' => 'xlsx', 'headerRow' => 3e0],
            ] as $name => $source
        ) {
            $json = file_get_contents(self::DIR . $name . '.expected.json');
            self::assertIsString($json);
            /** @var array<string, mixed> $expected */
            $expected = JsonValue::decode($json);

            $read = $this->read(new XlsxReader(), self::DIR . $name . '.xlsx', $source);
            self::assertSame(
                JsonValue::encode($expected['records']),
                JsonValue::encode($read['records'] ?? null),
                $name,
            );
        }
    }

    #[DataProvider('inflaters')]
    public function test_refuses_a_part_that_expands_more_than_200_times(bool $zipArchive): void
    {
        $entries = XlsxBuilder::entries('<row r="1">' . XlsxBuilder::text('A1', 'a') . '</row>'
            . str_repeat('<row/>', 100000));
        $read = $this->read(new XlsxReader(null, null, $zipArchive), $this->file(XlsxBuilder::zip($entries)));

        self::assertSame('invalid_source', $read['error'] ?? null);
        self::assertStringContainsString('expands more than 200 times', (string) $read['message']);
    }

    public function test_a_workbook_over_its_limit_is_too_large(): void
    {
        $file = $this->file(XlsxBuilder::workbook('<row r="1">' . XlsxBuilder::text('A1', 'a') . '</row>'));

        $read = $this->read(new XlsxReader(100), $file);
        self::assertSame('too_large', $read['error'] ?? null);
        self::assertSame('XLSX files are limited to 100 bytes', $read['message']);

        // 10 MiB, or the upload limit when it is lower (2 MiB in the unit suite's stub).
        self::assertSame(min(10 * self::MIB, wp_max_upload_size()), XlsxReader::maxBytes());
    }

    public function test_records_over_the_source_limit_are_too_large(): void
    {
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'a') . '</row>';
        for ($r = 2; $r < 50; ++$r) {
            $rows .= '<row r="' . $r . '">' . XlsxBuilder::text('A' . $r, str_repeat('x', 100)) . '</row>';
        }
        $read = $this->read(new XlsxReader(null, 1000), $this->file(XlsxBuilder::workbook($rows)));

        self::assertSame('too_large', $read['error'] ?? null);
        self::assertSame('The converted sheet exceeds the limit of 1000 bytes', $read['message']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeSheets(): array
    {
        $root = '<worksheet xmlns="' . XlsxBuilder::MAIN . '"><sheetData><row r="1">'
            . '<c r="A1" t="inlineStr"><is><t>&x;</t></is></c></row></sheetData></worksheet>';

        return [
            'an external DTD' => ['<?xml version="1.0"?><!DOCTYPE worksheet SYSTEM "http://127.0.0.1:9/x.dtd">'
                . $root],
            'an internal subset' => ['<?xml version="1.0"?><!DOCTYPE worksheet [<!ENTITY x "boom">]>' . $root],
            'an external entity' => ['<?xml version="1.0"?><!DOCTYPE worksheet [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
                . $root],
            'UTF-16' => ['<?xml version="1.0" encoding="UTF-16"?>' . $root],
        ];
    }

    #[DataProvider('unsafeSheets')]
    public function test_a_sheet_with_a_doctype_or_another_encoding_is_refused(string $sheet): void
    {
        $file = $this->file(XlsxBuilder::zip(XlsxBuilder::entries('', [], [0], $sheet)));

        foreach ([true, false] as $zipArchive) {
            $read = $this->read(new XlsxReader(null, null, $zipArchive), $file);
            self::assertSame('invalid_source', $read['error'] ?? null);
            self::assertStringNotContainsString('boom', JsonValue::encode($read));
            self::assertStringNotContainsString('root:', JsonValue::encode($read));
        }
    }

    public function test_an_invalid_template_source_is_refused_before_reading(): void
    {
        $file = $this->file('not a zip');

        $read = $this->read(new XlsxReader(), $file);
        self::assertSame('invalid_source', $read['error'] ?? null);
        self::assertSame('The file is not an .xlsx workbook (it is not a zip archive)', $read['message']);
    }

    /**
     * @param  array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function read(XlsxReader $reader, string $file, array $source = ['format' => 'xlsx']): array
    {
        $records = [];
        foreach ($reader->records($file, $source, []) as $seq => $record) {
            if ($record instanceof ReaderError) {
                if ($record->fatal) {
                    return ['error' => $record->code, 'message' => $record->message];
                }
                $records[] = ['seq' => $seq, 'error' => ['code' => $record->code]];
                continue;
            }
            $records[] = ['seq' => $seq, 'value' => $record];
        }

        return ['records' => $records];
    }

    private function file(string $bytes): string
    {
        $file = XlsxBuilder::file($bytes);
        $this->files[] = $file;

        return $file;
    }
}
