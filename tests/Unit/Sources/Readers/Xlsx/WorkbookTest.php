<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\Workbook;
use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use FluxImporter\Sources\Readers\Xlsx\ZipParts;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The workbook port (`xlsx-workbook.ts`), with EmDash's unit cases for date formats.
 */
final class WorkbookTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function formats(): array
    {
        $rows = [];
        foreach (
            [
                'yyyy-mm-dd', 'yyyy\\-mm\\-dd;@', 'd/m/yyyy', '[$-409]mmmm d, yyyy;@',
                '[$-F800]dddd\\,\\ mmmm\\ dd\\,\\ yyyy', 'h:mm AM/PM', 'hh:mm:ss', '[Red]dd/mm/yy', 'DD.MM.YYYY',
                'yyyy "year"',
            ] as $code
        ) {
            $rows[$code] = [$code, true];
        }
        foreach (
            [
                'General', '0.00', '#,##0', '0%', '0.00E+00', '#,##0.00\\ "€"',
                '_-* #,##0.00\\ [$€-1]_-;\\-* #,##0.00\\ [$€-1]_-;_-* "-"??\\ [$€-1]_-;_-@_-', '0 "days"',
                '"Due: "0', '0.0\\m', '[h]:mm', '[hh]:mm:ss', '[mm]:ss', '[ss].0', '[Red]0.00;[Blue]-0.00', '@',
            ] as $code
        ) {
            $rows[$code] = [$code, false];
        }

        return $rows;
    }

    #[DataProvider('formats')]
    public function test_is_date_format_as_in_emdash(string $code, bool $date): void
    {
        self::assertSame($date, Workbook::isDateFormat($code));
    }

    public function test_unescape_text_decodes_excel_escapes(): void
    {
        self::assertSame("a\r\nb", Workbook::unescapeText("a_x000D_\nb"));
        self::assertSame('_x0041_', Workbook::unescapeText('_x005F_x0041_'));
        self::assertSame('😀', Workbook::unescapeText('_xD83D__xDE00_'));
        self::assertSame("\u{FFFD}x", Workbook::unescapeText('_xD83D_x'));
        self::assertSame('plain', Workbook::unescapeText('plain'));
    }

    public function test_rich_text_joins_runs_without_phonetic_runs(): void
    {
        self::assertSame('Floor lamp', Workbook::richText([
            'r' => [['t' => 'Floor'], ['t' => ['@xml:space' => 'preserve', '#text' => ' lamp']]],
            'rPh' => ['t' => 'x'],
        ]));
        self::assertSame('a', Workbook::richText(['t' => 'a', 'r' => ['t' => 'b']]));
        self::assertSame('', Workbook::richText([]));
        self::assertSame('ab', Workbook::richText(['t' => ['a', 'b']]));
    }

    public function test_number_is_javascripts(): void
    {
        self::assertSame(3.0, Workbook::number(' 3 '));
        self::assertSame(0.0, Workbook::number(''));
        self::assertSame(16.0, Workbook::number('0x10'));
        self::assertSame(1.0, Workbook::number('1e0'));
        self::assertSame(INF, Workbook::number('Infinity'));
        self::assertNan(Workbook::number(null));
        self::assertNan(Workbook::number('1a'));
        self::assertNan(Workbook::number('0x1g'));
        self::assertSame(0, Workbook::integer(-0.0));
        self::assertNull(Workbook::integer(1.5));
        self::assertNull(Workbook::integer(-1.0));
    }

    public function test_reads_sheets_rels_and_the_date_system(): void
    {
        $entries = XlsxBuilder::entries('');
        $entries[1]['data'] = '<workbook xmlns:r="' . XlsxBuilder::REL . '"><workbookPr date1904="true"/><sheets>'
            . '<sheet name="A" r:id="rId1"/><sheet name="Chart" r:id="rId9"/><sheet name="B" r:id="rId4"/>'
            . '</sheets></workbook>';
        $entries[2]['data'] = '<Relationships>'
            . '<Relationship Id="rId1" Type="x/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId9" Type="x/chartsheet" Target="chartsheets/sheet1.xml"/>'
            . '<Relationship Id="rId4" Type="x/worksheet" Target="/xl/worksheets/../worksheets/b.xml"/>'
            . '<Relationship Id="rId5" Type="x/styles" Target="http://example.com/s.xml" TargetMode="External"/>'
            . '</Relationships>';
        $workbook = Workbook::read($this->parts($entries));

        self::assertSame(
            [['name' => 'A', 'part' => 'xl/worksheets/sheet1.xml'], ['name' => 'B', 'part' => 'xl/worksheets/b.xml']],
            $workbook->sheets,
        );
        self::assertTrue($workbook->date1904);
        self::assertSame('xl/styles.xml', $workbook->styles);
        self::assertNull($workbook->sharedStrings);
        self::assertSame('B', $workbook->choose('b')['name']);
        self::assertSame('B', $workbook->choose(2)['name']);
        self::assertSame('A', $workbook->choose(null)['name']);
    }

    public function test_choose_says_which_sheets_there_are(): void
    {
        $workbook = Workbook::read($this->parts(XlsxBuilder::entries('')));

        $this->expectException(XlsxError::class);
        $this->expectExceptionMessage('The workbook has no sheet named "Nope"; its sheets are "Sheet1"');
        $workbook->choose('Nope');
    }

    public function test_choose_by_a_number_past_the_last_sheet(): void
    {
        $workbook = Workbook::read($this->parts(XlsxBuilder::entries('')));

        $this->expectExceptionMessage('The workbook has 1 worksheet; there is no sheet 3');
        $workbook->choose(3);
    }

    public function test_date_styles_follow_built_in_and_custom_formats(): void
    {
        $entries = XlsxBuilder::entries('');
        $entries[4]['data'] = '<styleSheet><numFmts><numFmt numFmtId="14" formatCode="0.00"/>'
            . '<numFmt numFmtId="164" formatCode="d/m/yy"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/>'
            . '<xf numFmtId="164"/><xf numFmtId="22"/><xf numFmtId="46"/><xf/><xf numFmtId="x"/></cellXfs>'
            . '</styleSheet>';

        self::assertSame(
            [false, false, true, true, false, false, false],
            Workbook::dateStyles($this->parts($entries), 'xl/styles.xml'),
        );
    }

    public function test_shared_strings_are_capped(): void
    {
        $parts = $this->parts(XlsxBuilder::entries('', ['a', '<si><r><t>b</t></r><r><t>c</t></r></si>', 'd']));

        $strings = Workbook::sharedStrings($parts, 'xl/sharedStrings.xml');
        self::assertSame(3, $strings->count());
        self::assertSame('bc', $strings->get(1));

        $this->expectExceptionMessage('The workbook has more than 2 shared strings');
        Workbook::sharedStrings($parts, 'xl/sharedStrings.xml', 2);
    }

    public function test_a_file_without_a_workbook_part_is_refused(): void
    {
        $this->expectExceptionMessage('The file is not an Excel workbook (it has no xl/workbook.xml)');
        Workbook::read($this->parts([['name' => 'a.txt', 'data' => 'x']]));
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function parts(array $entries): ZipParts
    {
        $bytes = XlsxBuilder::zip($entries);

        return ZipParts::open($bytes, '', false);
    }
}
