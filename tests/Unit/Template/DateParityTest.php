<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Date conversions where the task 4 review's differential found WordPress parting from EmDash (Ruling 15, part 1
 * minors 1-5). Each expected value is what EmDash's `dateConverter` (Luxon 3.7.2) gives with "now" pinned to
 * 2026-12-01T03:00:00Z, so a time-only format reads tomorrow's or yesterday's date in some zones. These are
 * candidates for the shared `value-cases.json`.
 */
final class DateParityTest extends TestCase
{
    private const NOW_MS = 1796094000000;

    /**
     * @return array<string, array{0: ?string, 1: string, 2: ?string, 3: string, 4: array<string, mixed>}>
     */
    public static function cases(): array
    {
        return [
            'z = tz, gap' => ['yyyy-MM-dd HH:mm z', 'Europe/Paris', null, "2024-03-31 02:30 Europe/Paris", ['ok' => true, 'value' => '2024-03-31T01:30:00.000Z']],
            'z = tz, overlap' => ['yyyy-MM-dd HH:mm z', 'Europe/Paris', null, "2024-10-27 02:30 Europe/Paris", ['ok' => true, 'value' => '2024-10-27T00:30:00.000Z']],
            'z = tz in another case, overlap' => [
                'yyyy-MM-dd HH:mm z',
                'Europe/Paris',
                null,
                '2024-10-27 02:30 europe/paris',
                ['ok' => true, 'value' => '2024-10-27T01:30:00.000Z'],
            ],
            'z = tz, both lower case, overlap' => [
                'yyyy-MM-dd HH:mm z',
                'europe/paris',
                null,
                '2024-10-27 02:30 europe/paris',
                ['ok' => true, 'value' => '2024-10-27T00:30:00.000Z'],
            ],
            'z != tz, gap' => ['yyyy-MM-dd HH:mm z', 'UTC', null, "2024-03-31 02:30 Europe/Paris", ['ok' => true, 'value' => '2024-03-31T01:30:00.000Z']],
            'z = tz, plain' => ['yyyy-MM-dd HH:mm z', 'Europe/Paris', null, "2024-06-01 12:00 Europe/Paris", ['ok' => true, 'value' => '2024-06-01T10:00:00.000Z']],
            'HH:mm fills the day from now in UTC' => ['HH:mm', 'America/New_York', null, "10:00", ['ok' => true, 'value' => '2026-12-01T15:00:00.000Z']],
            'hh:mm a fills the day from now in UTC' => ['hh:mm a', 'America/New_York', null, "10:00 pm", ['ok' => true, 'value' => '2026-12-02T03:00:00.000Z']],
            'd fills the month from now in UTC' => ['d', 'America/New_York', null, "5", ['ok' => true, 'value' => '2026-12-05T05:00:00.000Z']],
            'EEEE' => ['EEEE', 'America/New_York', null, "Monday", ['ok' => true, 'value' => '2026-11-30T05:00:00.000Z']],
            'HH:mm Tokyo' => ['HH:mm', 'Asia/Tokyo', null, "23:30", ['ok' => true, 'value' => '2026-12-01T14:30:00.000Z']],
            'MM-dd Kiritimati' => ['MM-dd', 'Pacific/Kiritimati', null, "02-03", ['ok' => true, 'value' => '2026-02-02T10:00:00.000Z']],
            'UTC-0:30 keeps its sign' => [null, 'UTC-0:30', null, "2024-03-01T10:00", ['ok' => true, 'value' => '2024-03-01T10:30:00.000Z']],
            'utc-0:30 keeps its sign' => [null, 'utc-0:30', null, "2024-03-01T10:00", ['ok' => true, 'value' => '2024-03-01T10:30:00.000Z']],
            'UTC-00:30 keeps its sign' => [null, 'UTC-00:30', null, "2024-03-01T10:00", ['ok' => true, 'value' => '2024-03-01T10:30:00.000Z']],
            '-00:30 keeps its sign' => [null, '-00:30', null, "2024-03-01T10:00", ['ok' => true, 'value' => '2024-03-01T10:30:00.000Z']],
            'UTC+0:30' => [null, 'UTC+0:30', null, "2024-03-01T10:00", ['ok' => true, 'value' => '2024-03-01T09:30:00.000Z']],
            'ZZ -00:30' => ['yyyy-MM-dd HH:mm ZZ', 'UTC', null, "2024-03-01 10:00 -00:30", ['ok' => true, 'value' => '2024-03-01T10:30:00.000Z']],
            'X is a literal letter' => ['yyyy-MM-dd X', 'UTC', null, "2024-01-02 x", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'X matches X' => ['yyyy-MM-dd X', 'UTC', null, "2024-01-02 X", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'x matches X' => ['yyyy-MM-dd x', 'UTC', null, "2024-01-02 X", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'X alone is no unix time' => ['X', 'UTC', null, "1700000000", ['ok' => false, 'code' => 'invalid_date']],
            'X read with X' => ['X', 'UTC', null, "X", ['ok' => false, 'code' => 'invalid_date']],
            'literals alone' => ["'abc'", 'UTC', null, "abc", ['ok' => false, 'code' => 'invalid_date']],
            'quoted X' => ['yyyy-MM-dd\'X\'', 'UTC', null, "2024-01-02X", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'output X' => ['yyyy-MM-dd', 'UTC', 'X', "2024-01-02", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'output x' => ['yyyy-MM-dd', 'UTC', 'x', "2024-01-02", ['ok' => true, 'value' => '2024-01-02T00:00:00.000Z']],
            'Arabic-Indic hour digits' => ['yyyy-MM-dd HH', 'UTC', null, "2024-03-01 \u{660}\u{663}", ['ok' => false, 'code' => 'invalid_date']],
            'Arabic-Indic year digits' => ['yyyy-MM-dd', 'UTC', null, "\u{662}\u{660}\u{662}\u{664}-03-01", ['ok' => false, 'code' => 'invalid_date']],
            'fullwidth day digit' => ['d/M/yyyy', 'UTC', null, "\u{FF11}/3/2024", ['ok' => false, 'code' => 'invalid_date']],
            'ASCII digits' => ['yyyy-MM-dd HH', 'UTC', null, "2024-03-01 03", ['ok' => true, 'value' => '2024-03-01T03:00:00.000Z']],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('cases')]
    public function test_date_matches_emdash(?string $format, string $tz, ?string $output, string $in, array $expected): void
    {
        $result = ValueConverters::date($format, $tz, $output, null, self::NOW_MS)($in);

        self::assertSame($expected, $result['ok'] ? ['ok' => true, 'value' => $result['value']] : [
            'ok'   => false,
            'code' => $result['code'],
        ]);
    }
}
