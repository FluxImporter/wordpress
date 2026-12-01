<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\SharedStrings;
use FluxImporter\Sources\Readers\Xlsx\SheetConverter;
use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use FluxImporter\Sources\Readers\Xlsx\ZipParts;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The sheet port (`xlsx.ts`), with EmDash's unit cases for serial dates and column names.
 */
final class SheetConverterTest extends TestCase
{
    /**
     * @return list<array{0: float, 1: bool, 2: ?string}>
     */
    public static function serials(): array
    {
        return [
            [1, false, '1900-01-01'],
            [59, false, '1900-02-28'],
            [61, false, '1900-03-01'],
            [45352, false, '2024-03-01'],
            [45352.5, false, '2024-03-01T12:00:00'],
            [45352.000011574, false, '2024-03-01T00:00:01'],
            [0.75, false, '1899-12-31T18:00:00'],
            [0, true, '1904-01-01'],
            [43890, true, '2024-03-01'],
            [2958465, false, '9999-12-31'],
            [60, false, null],
            [60.5, false, null],
            [60, true, '1904-03-01'],
            [-1, false, null],
            [2958466, false, null],
            [NAN, false, null],
            [1e9, false, null],
            [1e9, true, null],
        ];
    }

    #[DataProvider('serials')]
    public function test_excel_date_as_in_emdash(float $serial, bool $date1904, ?string $iso): void
    {
        self::assertSame($iso, SheetConverter::excelDate($serial, $date1904));
    }

    public function test_column_names(): void
    {
        foreach ([0 => 'A', 25 => 'Z', 26 => 'AA', 701 => 'ZZ', 702 => 'AAA', 16383 => 'XFD'] as $index => $name) {
            self::assertSame($name, SheetConverter::columnName($index));
        }
    }

    public function test_cell_values(): void
    {
        $strings = new SharedStrings();
        $strings->add('zero');
        $converter = new SheetConverter('s', $strings, [false, true], false);

        self::assertSame(['json' => '"zero"', 'text' => 'zero'], $converter->value(['@t' => 's', 'v' => '0']));
        self::assertFalse($converter->value(['@t' => 's', 'v' => '1']));
        self::assertNull($converter->value(['@t' => 's', 'v' => '']));
        self::assertSame(['json' => '3.50', 'text' => '3.50'], $converter->value(['v' => '3.50']));
        self::assertFalse($converter->value(['v' => ' 3']));
        self::assertSame(['json' => '"1900-01-01"', 'text' => '1900-01-01'], $converter->value(['@s' => '1', 'v' => '1']));
        self::assertSame(['json' => 'true', 'text' => 'true'], $converter->value(['@t' => 'b', 'v' => 'true']));
        self::assertFalse($converter->value(['@t' => 'b', 'v' => '2']));
        self::assertNull($converter->value(['@t' => 'e', 'v' => '#N/A']));
        self::assertNull($converter->value(['@t' => 'str']));
        self::assertSame(['json' => '""', 'text' => ''], $converter->value(['@t' => 'inlineStr', 'is' => '']));
        self::assertFalse($converter->value(['@t' => 'x', 'v' => '1']));
        self::assertSame(
            ['json' => '"a"', 'text' => 'a'],
            $converter->value(['@t' => 'str', 'v' => ['@xml:space' => 'preserve', '#text' => 'a']]),
        );
    }

    public function test_cells_follow_references_or_the_previous_cell(): void
    {
        $converter = new SheetConverter('s', new SharedStrings(), [], false);

        $cells = $converter->cells(['c' => [['@r' => 'B1', 'v' => '1'], ['v' => '2'], '', ['@r' => 'b9', 'v' => '3']]]);
        self::assertSame([1, 2, 4], array_keys($cells));

        $this->expectException(XlsxError::class);
        $this->expectExceptionMessage('A cell in column XFE is past column XFD, the last column Excel has');
        $converter->cells(['c' => ['@r' => 'XFE1', 'v' => '1']]);
    }

    public function test_rows_must_come_in_order(): void
    {
        $parts = ZipParts::open(XlsxBuilder::workbook('<row r="2"/><row r="2"/>'), '', false);
        $converter = new SheetConverter('xl/worksheets/sheet1.xml', new SharedStrings(), [], false);

        $this->expectExceptionMessage('Row 2 comes after row 2; rows must be in order');
        iterator_to_array($converter->rows($parts));
    }

    public function test_rows_past_excels_last_are_refused(): void
    {
        $parts = ZipParts::open(XlsxBuilder::workbook('<row r="1048577"/>'), '', false);
        $converter = new SheetConverter('xl/worksheets/sheet1.xml', new SharedStrings(), [], false);

        $this->expectExceptionMessage('Row 1048577 is past row 1,048,576, the last row Excel has');
        iterator_to_array($converter->rows($parts));
    }
}
