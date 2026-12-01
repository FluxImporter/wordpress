<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\LuxonFormat;
use FluxImporter\Template\Zone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Luxon tokens WordPress implements (spec S6), checked against Luxon 3 on 2026-12-01.
 */
final class LuxonFormatTest extends TestCase
{
    /** 2026-12-01T12:00:00Z, the clock for formats without a date. */
    private const NOW = 1796126400000;

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: ?string}>
     */
    public static function parses(): iterable
    {
        yield 'day first' => ['31/12/2026 23:30', 'dd/MM/yyyy HH:mm', 'UTC', '2026-12-31T23:30:00.000Z'];
        yield 'month names' => ['3 march 2026', 'd MMMM yyyy', 'UTC', '2026-03-03T00:00:00.000Z'];
        yield 'short month' => ['Mar 3, 2026', 'MMM d, yyyy', 'UTC', '2026-03-03T00:00:00.000Z'];
        yield 'two-digit year, 19xx' => ['01/02/61', 'dd/MM/yy', 'UTC', '1961-02-01T00:00:00.000Z'];
        yield 'two-digit year, 20xx' => ['01/02/60', 'dd/MM/yy', 'UTC', '2060-02-01T00:00:00.000Z'];
        yield 'twelve-hour clock' => ['2026-05-04 7:05 pm', 'yyyy-MM-dd h:mm a', 'UTC', '2026-05-04T19:05:00.000Z'];
        yield 'offset in text' => ['2026-05-04 10:00 +0200', 'yyyy-MM-dd HH:mm ZZZ', 'UTC', '2026-05-04T08:00:00.000Z'];
        yield 'zone of the mapping' => ['2026-07-01 12:00', 'yyyy-MM-dd HH:mm', 'Europe/Bucharest', '2026-07-01T09:00:00.000Z'];
        yield 'quoted literal' => ['2026-05-04T10:00:00.250', "yyyy-MM-dd'T'HH:mm:ss.SSS", 'UTC', '2026-05-04T10:00:00.250Z'];
        yield 'weekday that agrees' => ['Monday 30 November 2026', 'EEEE d MMMM yyyy', 'UTC', '2026-11-30T00:00:00.000Z'];
        yield 'weekday that disagrees' => ['Tuesday 30 November 2026', 'EEEE d MMMM yyyy', 'UTC', null];
        yield 'no such day' => ['31/02/2026', 'dd/MM/yyyy', 'UTC', null];
        yield 'text left over' => ['2026-05-04x', 'yyyy-MM-dd', 'UTC', null];
        yield 'Sept is not a month' => ['4 Sept 2026', 'd MMM yyyy', 'UTC', null];
        yield 'time alone is today' => ['08:15', 'HH:mm', 'UTC', '2026-12-01T08:15:00.000Z'];
    }

    #[DataProvider('parses')]
    public function test_parses_as_luxon_does(string $text, string $format, string $zone, ?string $expected): void
    {
        $tz = Zone::named($zone);
        self::assertNotNull($tz);
        $parsed = LuxonFormat::parse($text, $format, $tz, self::NOW);

        if (null === $expected) {
            self::assertNull($parsed);
            return;
        }
        self::assertNotNull($parsed);
        $offset = $parsed['offset'] ?? ($parsed['zone'] ?? $tz)->offset($parsed['wall']);
        self::assertSame($expected, LuxonFormat::iso($parsed['wall'] - $offset * 60000));
    }

    public function test_formats_every_output_token(): void
    {
        $ms = 1777885505250; // 2026-05-04T09:05:05.250Z, a Monday.
        $zone = Zone::named('Europe/Bucharest');
        self::assertNotNull($zone);

        self::assertSame(
            '2026 26 5 05 May May 4 04 124 1 Mon Monday 12 12 PM 5 05 5 05 250 +3 +03:00 +0300 Europe/Bucharest',
            LuxonFormat::format(
                $ms,
                'yyyy yy M MM MMM LLL d dd o E EEE EEEE H HH a m mm s ss SSS Z ZZ ZZZ z',
                $zone,
            ),
        );
        self::assertSame('1777885505 1777885505250', LuxonFormat::format($ms, 'X x', Zone::utc()));
        // Luxon 3.7.2: '' between tokens is a quote, inside a quoted run it ends one run and starts the next.
        self::assertSame('at 9 oclock', LuxonFormat::format($ms, "'at' h 'o''clock'", Zone::utc()));
        self::assertSame("9'5", LuxonFormat::format($ms, "h''m", Zone::utc()));
    }

    public function test_unix_tokens_are_literal_letters_when_parsing_as_in_luxon(): void
    {
        // Output tokens only: `unix` and `unixMs` read Unix times.
        self::assertNull(LuxonFormat::parse('1777885505', 'X', Zone::utc(), self::NOW));
        self::assertNull(LuxonFormat::parse('1777885505250', 'x', Zone::utc(), self::NOW));
        // Literal and case-insensitive, and a format of literals alone reads no date.
        self::assertNull(LuxonFormat::parse('X', 'X', Zone::utc(), self::NOW));
        self::assertNull(LuxonFormat::parse('abc', "'abc'", Zone::utc(), self::NOW));
        self::assertNotNull(LuxonFormat::parse('2024 x', 'yyyy X', Zone::utc(), self::NOW));
        self::assertNotNull(LuxonFormat::parse('X 2024', 'x yyyy', Zone::utc(), self::NOW));
    }

    public function test_iso_reading_follows_from_iso(): void
    {
        $utc = Zone::utc();
        self::assertNotNull(LuxonFormat::parseIso('2026-W49-2', $utc, self::NOW));
        self::assertNotNull(LuxonFormat::parseIso('2026-335', $utc, self::NOW));
        self::assertNotNull(LuxonFormat::parseIso('20261201t101500', $utc, self::NOW));
        self::assertNull(LuxonFormat::parseIso('2026-12-01 10:15', $utc, self::NOW));
        self::assertSame(
            '2026-12-01T00:00:00.000Z',
            LuxonFormat::iso((int) (LuxonFormat::parseIso('2026-11-30T24:00', $utc, self::NOW)['wall'] ?? 0)),
        );
    }

    public function test_refuses_tokens_wordpress_does_not_implement(): void
    {
        self::assertNull(LuxonFormat::unsupportedToken("yyyy-MM-dd'T'HH:mm:ss.SSS ZZ"));
        self::assertNull(LuxonFormat::unsupportedToken('X'));
        self::assertSame('DD', LuxonFormat::unsupportedToken('DD'));
        self::assertSame('ddd', LuxonFormat::unsupportedToken('ddd'));
        self::assertSame('T', LuxonFormat::unsupportedToken('yyyy-MM-ddTHH:mm'));
        self::assertSame(['yyyy', '-', 'MM'], array_column(LuxonFormat::split('yyyy-MM'), 'text'));
    }
}
