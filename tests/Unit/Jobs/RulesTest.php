<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\Missing;
use FluxImporter\Jobs\Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `Rules` and `Missing`'s pure parts are EmDash's (`engine/rules.ts`, `engine/missing.ts`, `engine/jobs.ts`): every
 * case of the shared `rules-cases.json` answers the same here (spec M1, M2, M4, M7, M8, M11).
 */
final class RulesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/rules-cases.json';

    /**
     * The end of EmDash's threshold refusal that WordPress leaves out (Task 24d, `template-format.md` §3): a WordPress
     * job reads the source's last fetch and never fetches, so it has no `force`. The rest is word for word.
     */
    private const EMDASH_FORCE = ' (with force: true for an unchanged URL source).';

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $all = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
        $rows = [];
        foreach ((array) $all as $fn => $cases) {
            foreach ((array) $cases as $i => $case) {
                $rows[sprintf('%s %d', $fn, $i)] = [(string) $fn, (array) $case];
            }
        }

        return $rows;
    }

    public function test_the_fixture_holds_every_function(): void
    {
        $fns = array_values(array_unique(array_column(self::cases(), 0)));
        self::assertSame(
            ['modeSkip', 'narrowRecord', 'editedMappings', 'sameFields', 'protectPlan', 'missingLimit', 'enterMissing', 'count'],
            $fns,
        );
    }

    public function test_the_refusal_names_no_force(): void
    {
        $refusals = 0;
        foreach (self::cases() as [$fn, $c]) {
            foreach ('count' === $fn ? $c['result']['warnings'] : [] as $w) {
                // Every EmDash refusal ends with the clause WordPress leaves out, so the cases below compare the rest.
                $refusals += str_ends_with($w, self::EMDASH_FORCE) ? 1 : 0;
            }
        }
        self::assertGreaterThan(0, $refusals);

        $t = Missing::threshold(3, 4, 0, false, 25, 'shop-feed');
        self::assertIsString($t['warning']);
        self::assertStringEndsWith('import it again with the job option missing: { maxPercent: 75 } to apply it.', $t['warning']);
        self::assertStringNotContainsString('force', $t['warning']);
    }

    /**
     * @param array<string, mixed> $c
     */
    #[DataProvider('cases')]
    public function test_matches_emdash_rules_cases(string $fn, array $c): void
    {
        match ($fn) {
            'modeSkip' => self::assertSame($c['warning'], Rules::modeSkip(
                (string) $c['mode'],
                $c['entry']['id'] ?? null,
                $c['existing']['status'] ?? null,
                $c['existing']['entryId'] ?? null,
            )),
            'narrowRecord' => self::assertSame(
                array_values(array_filter(
                    self::recordNames($c['record']),
                    static fn (string $n): bool => in_array($n, $c['names'], true)
                        || ('publishAt' === $n && array_key_exists('publishAt', $c['narrowed'])),
                )),
                Rules::narrow(self::recordNames($c['record']), $c['keep']),
            ),
            'editedMappings' => self::assertSame($c['edited'], Rules::edited($c['names'], $c['stored'], $c['current'])),
            'sameFields' => self::assertSame($c['same'], Rules::sameFields($c['a'], $c['b'])),
            'protectPlan' => self::assertSame($c['result'], Rules::protect(
                $c['plan'],
                // The fixture's record (README `protectPlan`): `publishAt` is no mapping a change can be guarded by.
                [
                    'slug',
                    'post_title',
                    'meta:price',
                    'post_excerpt',
                    'taxonomies.category',
                    'taxonomies.post_tag',
                    'publishAt',
                    'publishedAt',
                ],
                $c['guarded'],
            )),
            'missingLimit' => self::assertSame($c['limit'], Rules::missingLimit($c['missing'], $c['option'])),
            'enterMissing' => self::assertSame($c['result'], self::entered($c)),
            'count' => self::assertSame(self::counted($c), self::threshold($c)),
            default => self::fail('Unknown function ' . $fn),
        };
    }

    /**
     * The mapping names of a fixture record, in `RecordPlanner::mappedValues()`'s order: fields, slug, `publishAt`,
     * taxonomies.
     *
     * @param  array<string, mixed> $record
     * @return list<string>
     */
    private static function recordNames(array $record): array
    {
        return array_merge(
            array_keys($record['data']),
            isset($record['slug']) ? ['slug'] : [],
            array_key_exists('publishAt', $record) ? ['publishAt'] : [],
            array_map(static fn (string $n): string => 'taxonomies.' . $n, array_keys($record['links']['taxonomies'] ?? [])),
        );
    }

    /**
     * @param  array<string, mixed> $c
     * @return array<string, mixed>
     */
    private static function entered(array $c): array
    {
        $entry = Missing::entry($c['limit'], (int) $c['unkeyed'], $c['counters']);

        return [
            'done' => ! $entry['enter'],
            'verdict' => null === $entry['warning'] ? null : 'skipped',
            'stage' => $entry['enter'] ? 'count' : (null === $entry['warning'] ? null : 'done'),
            'warnings' => null === $entry['warning'] ? [] : [$entry['warning']],
        ];
    }

    /**
     * What the fixture's count stage ends with: the verdict, the stage after it and the warning.
     *
     * @param  array<string, mixed> $c
     * @return array<string, mixed>
     */
    private static function counted(array $c): array
    {
        return [
            'owned' => $c['result']['owned'],
            'found' => $c['result']['found'],
            'verdict' => $c['result']['verdict'],
            'stage' => $c['result']['stage'],
            'warnings' => array_map(
                static fn (string $w): string => str_replace(self::EMDASH_FORCE, '.', $w),
                $c['result']['warnings'],
            ),
        ];
    }

    /**
     * @param  array<string, mixed> $c
     * @return array<string, mixed>
     */
    private static function threshold(array $c): array
    {
        // The page's candidates: from no saved source, from the job's own (S1), and, for a foreign case, from S2.
        $sources = $c['foreign'] ? [null, 'S1', 'S2', 'S1'] : [null, 'S1', null];
        $state = Missing::start(0);
        $state['owned'] = (int) $c['owned'];
        $state['found'] = (int) $c['found'];
        $refused = Missing::foreignRefusal($state, 'shop-feed', $sources, 'S1');
        if (null !== $refused) {
            return [
                'owned' => $refused['owned'],
                'found' => $refused['found'],
                'verdict' => $refused['verdict'],
                'stage' => $refused['stage'],
                'warnings' => [$refused['warning'] ?? ''],
            ];
        }
        $t = Missing::threshold(
            (int) $c['found'],
            (int) $c['owned'],
            (int) $c['created'],
            (bool) $c['dryRun'],
            (int) $c['maxPercent'],
            'shop-feed',
        );

        return [
            'owned' => (int) $c['owned'],
            'found' => (int) $c['found'],
            'verdict' => $t['verdict'],
            'stage' => $t['stage'],
            'warnings' => null === $t['warning'] ? [] : [$t['warning']],
        ];
    }
}
