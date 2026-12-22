<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\LuxonFormat;
use FluxImporter\Template\PublishedAt;
use FluxImporter\Template\Rfc2822;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The date format `"rfc2822"` (template-format.md §12.1): the grammar, each zone, two-digit years, comments, and the
 * `date` mapping and `publishedAt` readings built on it. The shared `value-cases.json` and `published-at-cases.json`
 * pin the same reading against EmDash.
 */
final class Rfc2822Test extends TestCase
{
    public function test_parses_fields_and_offset(): void
    {
        self::assertSame(
            [
                'fields' => ['year' => 2026, 'month' => 11, 'day' => 20, 'hour' => 9, 'minute' => 30, 'second' => 5],
                'offsetMinutes' => 120,
            ],
            Rfc2822::parse('Fri, 20 Nov 2026 09:30:05 +0200'),
        );
        self::assertSame(
            [
                'fields' => ['year' => 2003, 'month' => 6, 'day' => 1, 'hour' => 4, 'minute' => 0, 'second' => 0],
                'offsetMinutes' => null,
            ],
            Rfc2822::parse('1 Jun 2003 04:00'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function zones(): array
    {
        return [
            'GMT' => ['GMT', 0],
            'UT' => ['UT', 0],
            'Z' => ['Z', 0],
            'gmt' => ['gmt', 0],
            '+0000' => ['+0000', 0],
            '-0000' => ['-0000', 0],
            '+0200' => ['+0200', 120],
            '-0930' => ['-0930', -570],
            'EST' => ['EST', -300],
            'EDT' => ['EDT', -240],
            'CST' => ['CST', -360],
            'CDT' => ['CDT', -300],
            'MST' => ['MST', -420],
            'MDT' => ['MDT', -360],
            'PST' => ['PST', -480],
            'pdt' => ['pdt', -420],
        ];
    }

    #[DataProvider('zones')]
    public function test_reads_each_zone(string $zone, int $offset): void
    {
        self::assertSame($offset, Rfc2822::parse('Tue, 10 Jun 2003 04:00:00 ' . $zone)['offsetMinutes'] ?? 'none');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refused(): array
    {
        return [
            'a zone without its space' => ['Mon, 20 Nov 2026 09:30:00+0200'],
            'a named zone without its space' => ['Mon, 20 Nov 2026 09:30:00GMT'],
            'an unknown zone' => ['10 Jun 2003 04:00 XYZ'],
            'an offset past 23:59' => ['10 Jun 2003 04:00 +2400'],
            'an unmatched (' => ['Mon, 20 Nov 2026 09:30 (unmatched GMT'],
            'an unmatched )' => ['Mon, 20 Nov 2026 09:30 GMT)'],
            '31 Feb' => ['31 Feb 2003 04:00 GMT'],
            'day 0' => ['0 Feb 2003 04:00 GMT'],
            '24:00' => ['10 Jun 2003 24:00 GMT'],
            'a 60th second' => ['10 Jun 2003 23:59:60 GMT'],
            'an ISO string' => ['2003-06-10T04:00:00Z'],
            'no time' => ['10 Jun 2003'],
            'a one-digit hour' => ['10 Jun 2003 4:00 GMT'],
            'a three-digit year' => ['10 Jun 203 04:00 GMT'],
            'fractions of a second' => ['Fri, 01 Mar 2024 09:30:00.250 GMT'],
            'a long month name' => ['10 June 2003 04:00 GMT'],
            'a long day name' => ['Monday, 10 Jun 2003 04:00 GMT'],
            'a space before the comma' => ['Mon , 10 Jun 2003 04:00 GMT'],
            'a day name without its comma' => ['Mon 10 Jun 2003 04:00 GMT'],
            'other whitespace inside' => ["10\u{00A0}Jun 2003 04:00 GMT"],
            'a no-break space before' => ["\u{00A0}Tue, 10 Jun 2003 04:00:00 GMT"],
            'a form feed after' => ["Tue, 10 Jun 2003 04:00:00 GMT\f"],
            'a vertical tab after' => ["Tue, 10 Jun 2003 04:00:00 GMT\v"],
            'a NUL after' => ["Tue, 10 Jun 2003 04:00:00 GMT\0"],
            'a one-digit minute' => ['10 Jun 2003 09:5 GMT'],
            'a five-digit year' => ['10 Jun 20003 04:00 GMT'],
            'an unknown day name' => ['Foo, 10 Jun 2003 04:00 GMT'],
            'empty' => [''],
        ];
    }

    #[DataProvider('refused')]
    public function test_refuses(string $text): void
    {
        self::assertNull(Rfc2822::parse($text));
    }

    public function test_accepts_the_loose_forms_real_feeds_write(): void
    {
        $at = static fn (string $text): ?array => Rfc2822::parse($text)['fields'] ?? null;
        $june10 = ['year' => 2003, 'month' => 6, 'day' => 10, 'hour' => 4, 'minute' => 0, 'second' => 0];

        self::assertSame($june10, $at('10 Jun 2003 04:00:00 GMT'), 'no day name');
        self::assertSame($june10, $at('Fri, 10 Jun 2003 04:00:00 GMT'), 'a day name that does not match is ignored');
        self::assertSame($june10, $at('tue, 10 jun 2003 04:00:00 gmt'), 'any case');
        self::assertSame($june10, $at('Tue,10 Jun 2003 04:00:00 GMT'), 'no space after the comma');
        self::assertSame(1, $at('Mon, 1 Jun 2003 04:00:00 GMT')['day'] ?? null, 'a one-digit day');
        self::assertSame(
            $june10,
            $at("  Tue,\t10   Jun 2003\r\n04:00:00   GMT  "),
            'runs of space, tab, CR and LF are one space',
        );
        self::assertSame(
            $june10,
            $at('Tue, 10 Jun 2003 04:00 (sent (late) by hand) GMT'),
            'comments nest and become a space',
        );
        self::assertSame($june10, $at('Tue,(day)10 Jun 2003 04:00 GMT'), 'a comment is a space');
        self::assertSame(120, Rfc2822::parse('Mon, 1 jun 03 04:00:00 +0200 (CEST)')['offsetMinutes'] ?? null);
    }

    public function test_reads_two_digit_years_as_rfc_5322_says(): void
    {
        $year = static fn (string $yy): ?int => Rfc2822::parse('1 Jan ' . $yy . ' 00:00 GMT')['fields']['year'] ?? null;

        self::assertSame([2000, 2049, 1950, 1999], [$year('00'), $year('49'), $year('50'), $year('99')]);
        self::assertSame(29, Rfc2822::parse('29 Feb 2004 04:00 GMT')['fields']['day'] ?? null, 'a leap day');
        self::assertNull(Rfc2822::parse('29 Feb 2003 04:00 GMT'));
    }

    /**
     * @return array<string, array{0: mixed, 1: string|null, 2?: string}>
     */
    public static function conversions(): array
    {
        return [
            'GMT' => ['Tue, 10 Jun 2003 04:00:00 GMT', '2003-06-10T04:00:00.000Z'],
            '+0530' => ['Tue, 10 Jun 2003 04:00:00 +0530', '2003-06-09T22:30:00.000Z'],
            'EST' => ['10 Jun 2003 04:00 EST', '2003-06-10T09:00:00.000Z'],
            'no zone, in UTC' => ['Mon, 20 Nov 2026 09:30:00', '2026-11-20T09:30:00.000Z'],
            'no zone, in tz' => ['10 Jun 2003 04:00:00', '2003-06-10T01:00:00.000Z', 'Europe/Bucharest'],
            'a zone wins over tz' => ['10 Jun 2003 04:00:00 GMT', '2003-06-10T04:00:00.000Z', 'Europe/Bucharest'],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('conversions')]
    public function test_a_date_mapping_reads_rfc2822(mixed $input, ?string $iso, string $tz = 'UTC'): void
    {
        $result = ValueConverters::date('rfc2822', $tz, null, null)($input);

        self::assertTrue($result['ok'], ($result['code'] ?? '') . ': ' . ($result['message'] ?? ''));
        self::assertSame($iso, $result['value']);
    }

    /**
     * @return array<string, array{0: mixed, 1: string, 2?: string}>
     */
    public static function failures(): array
    {
        return [
            'a number' => [1054000000, 'invalid_date'],
            'a boolean' => [true, 'invalid_date'],
            'a list' => [['10 Jun 2003 04:00 GMT'], 'not_scalar'],
            'an ISO string' => ['2003-06-10T04:00:00Z', 'invalid_date'],
            'a DST gap in tz' => ['31 Mar 2024 03:30', 'invalid_date', 'Europe/Bucharest'],
            'a no-break space around it' => ["\u{00A0}Tue, 10 Jun 2003 04:00:00 GMT\u{00A0}", 'invalid_date'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_date_mapping_refuses(mixed $input, string $code, string $tz = 'UTC'): void
    {
        $result = ValueConverters::date('rfc2822', $tz, null, null)($input);

        self::assertFalse($result['ok']);
        self::assertSame($code, $result['code']);
    }

    public function test_the_gap_message_names_the_zone(): void
    {
        $result = ValueConverters::date('rfc2822', 'Europe/Bucharest', null, null)('31 Mar 2024 03:30');

        self::assertSame('"31 Mar 2024 03:30" does not exist in Europe/Bucharest (the clocks skip it)', $result['message'] ?? null);
    }

    public function test_formats_into_a_text_target_with_output(): void
    {
        $result = ValueConverters::date('rfc2822', 'America/New_York', 'yyyy-MM-dd HH:mm', 'string')(
            'Tue, 10 Jun 2003 04:00:00 GMT',
        );

        self::assertSame('2003-06-10 00:00', $result['value'] ?? null);
    }

    public function test_names_no_timezone_only_without_a_zone(): void
    {
        self::assertTrue(PublishedAt::namesNoTimezone('Fri, 01 Mar 2024 09:30:00', 'rfc2822', 0));
        self::assertTrue(PublishedAt::namesNoTimezone(' 1 Mar 2024 09:30 (local) ', 'rfc2822', 0));
        self::assertFalse(PublishedAt::namesNoTimezone('Fri, 01 Mar 2024 09:30:00 GMT', 'rfc2822', 0));
        self::assertFalse(PublishedAt::namesNoTimezone('Fri, 01 Mar 2024 09:30:00 +0200', 'rfc2822', 0));
        self::assertFalse(PublishedAt::namesNoTimezone('Fri, 01 Mar 2024 09:30:00 est', 'rfc2822', 0));
        self::assertFalse(PublishedAt::namesNoTimezone('not a date', 'rfc2822', 0), 'unreadable text says nothing');
    }

    public function test_is_a_named_format_the_token_check_skips(): void
    {
        self::assertTrue(LuxonFormat::isNamed('rfc2822'));
        self::assertTrue(LuxonFormat::isNamed('unix'));
        self::assertTrue(LuxonFormat::isNamed('unixMs'));
        self::assertFalse(LuxonFormat::isNamed('RFC2822'));
        self::assertFalse(LuxonFormat::isNamed('yyyy-MM-dd'));

        $template = static fn (array $publishedAt, array $field): array => [
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'k'], 'meta:d' => $field],
            'publishedAt' => $publishedAt,
            'publishAt' => ['from' => 'p', 'format' => 'rfc2822'],
        ];
        $problems = (new TemplateValidator())->validate($template(
            ['from' => 'v', 'format' => 'rfc2822'],
            ['type' => 'date', 'from' => 'd', 'format' => 'rfc2822'],
        ));

        self::assertSame([], array_map('strval', $problems));
    }
}
