<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\LogCsv;
use FluxImporter\Jobs\RecordRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `LogCsv::cell` is EmDash's `csvCell` (engine/log.ts): every case of the shared `csv-cell-cases.json` writes the same
 * here. Inputs are decoded with objects as `stdClass`, so `{}` stays an object and `[]` a list, as in JavaScript.
 */
final class LogCsvTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/csv-cell-cases.json';

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURE), false, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ((array) $cases as $case) {
            // A case without an input is JavaScript's undefined, which writes as null does.
            $rows[(string) $case->name] = [property_exists($case, 'input') ? $case->input : null, (string) $case->output];
        }

        return $rows;
    }

    public function test_the_fixture_covers_each_rule(): void
    {
        $cases = self::cases();
        self::assertGreaterThanOrEqual(80, count($cases));
        foreach (['undefined', 'formula-equals', 'formula-cr', 'space-then-equals', 'quote', 'lf', 'object'] as $name) {
            self::assertArrayHasKey($name, $cases);
        }
    }

    #[DataProvider('cases')]
    public function test_matches_emdash_csv_cells(mixed $input, string $output): void
    {
        self::assertSame($output, LogCsv::cell($input));
    }

    public function test_formula_prefixes_quoted(): void
    {
        // A spreadsheet runs a cell that starts with = + - @ tab or CR: each gets a ' first.
        self::assertSame("'=SUM(A1:A9)", LogCsv::cell('=SUM(A1:A9)'));
        self::assertSame("'+1", LogCsv::cell('+1'));
        self::assertSame("'-1", LogCsv::cell(-1));
        self::assertSame("'@x", LogCsv::cell('@x'));
        self::assertSame("'\tx", LogCsv::cell("\tx"));
        // A prefixed cell that also needs quoting is quoted around the prefix, its quotes doubled.
        self::assertSame('"\'=HYPERLINK(""http://x"",""y"")"', LogCsv::cell('=HYPERLINK("http://x","y")'));
        self::assertSame("\"'\rx\"", LogCsv::cell("\rx"));
        // Only the first character counts: a space before the formula is quoted instead, so it reads as text.
        self::assertSame('" =1"', LogCsv::cell(' =1'));
        self::assertSame("\"\u{A0}=1\"", LogCsv::cell("\u{A0}=1"));
        self::assertSame('a=b', LogCsv::cell('a=b'));
        // Text that isn't UTF-8 is quoted rather than guessed at.
        self::assertSame("\"\xFFx\"", LogCsv::cell("\xFFx"));
    }

    public function test_a_row_is_written_in_log_columns_order(): void
    {
        self::assertSame(
            "record,status,source_key,entry_id,action,error_code,error_field,message,warnings,map,parent_key\r\n",
            LogCsv::line(LogCsv::COLUMNS),
        );
        $row = new RecordRow(
            RecordRow::FAILED,
            '=A1',
            12,
            'update',
            [['field' => 'post_title', 'before' => 'a', 'after' => 'b']],
            [
                ['field' => 'meta:price', 'code' => 'invalid_number', 'message' => '"x" is not a number'],
                ['code' => 'other', 'message' => 'Second'],
            ],
            [['field' => 'post_content', 'code' => 'removed_markup', 'message' => 'Removed 1'], ['code' => 'w', 'message' => 'M']],
            4,
        );
        self::assertSame(
            "5,failed,'=A1,12,update,invalid_number,meta:price,\"\"\"x\"\" is not a number; Second\","
            . "post_content: removed_markup: Removed 1; w: M,,\r\n",
            LogCsv::line(LogCsv::cells($row, 5)),
        );
        // A row with nothing to say leaves those cells empty; a missing-phase row has no record number.
        self::assertSame(
            ",removed,,,trash,,,,,,\r\n",
            LogCsv::line(LogCsv::cells(new RecordRow(RecordRow::REMOVED, null, null, 'trash'), null)),
        );
    }

    public function test_a_childs_row_ends_with_its_map_and_its_parents_key(): void
    {
        $row = new RecordRow(RecordRow::CREATED, 'C1-1', 13, 'create', childMap: 'sessions', parentKey: '=C1');
        self::assertSame("2,created,C1-1,13,create,,,,,sessions,'=C1\r\n", LogCsv::line(LogCsv::cells($row, 2)));
    }
}
