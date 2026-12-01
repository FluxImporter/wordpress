<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\Diff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `Diff::same` is EmDash's `same` (engine/diff.ts): every case of the shared `diff-cases.json` answers the same here.
 * Values are decoded with objects as `stdClass`, so `{"0": 1}` stays an object and never passes for `[1]`.
 */
final class DiffTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/diff-cases.json';

    /**
     * @return array<string, array{0: mixed, 1: mixed, 2: string, 3: bool}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURE), false, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ((array) $cases as $i => $case) {
            $name = sprintf(
                '%d %s %s %s',
                $i,
                $case->how,
                (string) json_encode($case->before),
                (string) json_encode($case->after),
            );
            $rows[$name] = [$case->before, $case->after, (string) $case->how, (bool) $case->same];
        }

        return $rows;
    }

    public function test_the_fixture_holds_every_comparison(): void
    {
        $hows = array_values(array_unique(array_column(self::cases(), 2)));
        sort($hows);
        self::assertSame(['boolean', 'deep', 'instant', 'plain'], $hows);
        self::assertGreaterThanOrEqual(200, count(self::cases()));
    }

    #[DataProvider('cases')]
    public function test_matches_emdash_same_cases(mixed $before, mixed $after, string $how, bool $same): void
    {
        self::assertSame($same, Diff::same($before, $after, $how));
    }

    public function test_arrays_from_wordpress_compare_as_their_json_shape(): void
    {
        self::assertTrue(Diff::same(['b' => 2, 'a' => 1], ['a' => 1, 'b' => 2], 'deep'));
        self::assertFalse(Diff::same(['b', 'a'], ['a', 'b'], 'deep'));
        self::assertTrue(Diff::same(['a' => 1], '{"a":1}', 'plain'));
        self::assertTrue(Diff::same(1.0, 1, 'plain'));
        self::assertTrue(Diff::same(1, true, 'boolean'));
    }

    public function test_how_follows_the_mapping_type(): void
    {
        self::assertSame('instant', Diff::comparisonOf(['type' => 'date']));
        self::assertSame('boolean', Diff::comparisonOf(['type' => 'boolean']));
        self::assertSame('deep', Diff::comparisonOf(['type' => 'json']));
        self::assertSame('deep', Diff::comparisonOf(['type' => 'multiSelect']));
        self::assertSame('plain', Diff::comparisonOf(['type' => 'string']));
        self::assertSame('plain', Diff::comparisonOf([]));
    }

    /**
     * What V8's `Date.parse` reads under `TZ=UTC` (Node 22), for forms the shared fixture leaves out.
     */
    public function test_reads_dates_as_v8_does(): void
    {
        $cases = [
            '2026-04-31' => '2026-05-01T00:00:00.000Z',
            '2026-02-30T00:00:00Z' => '2026-03-02T00:00:00.000Z',
            '2026-12-01t06:00:00z' => '2026-12-01T06:00:00.000Z',
            '2026-12-01T06:00:00.123456Z' => '2026-12-01T06:00:00.123Z',
            '2026-12-01T06:00:00+23:59' => '2026-11-30T06:01:00.000Z',
            '2026-12-01 6:0' => '2026-12-01T06:00:00.000Z',
            '2026-12-01 06:00:00 GMT+0200' => '2026-12-01T04:00:00.000Z',
            '2026/12/1' => '2026-12-01T00:00:00.000Z',
            '1/12/2026' => '2026-01-12T00:00:00.000Z',
            'dec 1, 2026' => '2026-12-01T00:00:00.000Z',
            'Tuesday, December 1, 2026' => '2026-12-01T00:00:00.000Z',
            'Tue Dec 01 2026 06:00:00 GMT+0000 (Coordinated Universal Time)' => '2026-12-01T06:00:00.000Z',
            'Feb 30, 2026' => '2026-03-02T00:00:00.000Z',
            '+002026-12-01T06:00:00Z' => '2026-12-01T06:00:00.000Z',
        ];
        foreach ($cases as $text => $iso) {
            self::assertSame(Diff::parseDate($iso), Diff::parseDate($text), $text);
            self::assertNotNull(Diff::parseDate($text), $text);
        }
        foreach (['2026-12-01T24:30:00Z', '2026-12-01T23:60:00Z', '2026-04-32', '2026-12-01T06:00:00+24:00',
            '2026-12-01T6:00:00Z', '2026-12-01 06', '13/01/2026', '-000000-01-01T00:00:00Z', '2026-13-01 00:00:00',
            '2026-12-01T06Z', '1764568800000', 'now'] as $text) {
            self::assertNull(Diff::parseDate($text), $text);
        }
    }
}
