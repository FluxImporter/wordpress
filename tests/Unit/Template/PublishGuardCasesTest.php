<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\PublishWarnings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of `tests/Fixtures/shared/publish-guard-cases.json` (connectors.md §2.18.5, D43, D50, D72) gives the same
 * guard key, filter and warnings here. `publishDefault` is EmDash's alone: WordPress keeps the job option `publish` on
 * for every source. A URL source (`kind` null) never reaches `forJob()` (`JobRunner::create()`), so it has no guard.
 */
final class PublishGuardCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/publish-guard-cases.json';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $json = file_get_contents(self::FIXTURE);
        self::assertIsString($json);
        $cases = json_decode($json, true);
        self::assertIsArray($cases);

        $rows = [];
        foreach ($cases as $i => $case) {
            self::assertIsArray($case);
            $rows[sprintf('%d %s %s', $i, $case['kind'] ?? 'url', JsonValue::encode($case['config']))] = [$case];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_the_case_gives_the_same_guard(array $case): void
    {
        $kind = $case['kind'];
        if (null === $kind) {
            self::assertNull($case['warning']);
            self::assertNull($case['warningWithAlternative']);
            self::assertNull($case['warningWithRecordedFilter']);

            return;
        }
        self::assertIsString($kind);
        $key = PublishWarnings::guardKeyOf($kind, $case['config']);
        self::assertSame($case['guardKey'], $key);
        $guard = PublishWarnings::guardOf($kind, $key);
        self::assertSame($case['filter'], $guard['filter'] ?? null);
        self::assertSame($case['warning'], null === $guard ? null : $guard['text']);

        $template = [
            'source' => ['format' => 'jsonl'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
        ];
        self::assertSame($case['warning'], PublishWarnings::forJob('', $template, true, true, $kind, $key));

        // The alternative: the filter as the wizard inserted it, recorded, with the unpublish rule the job runs; an
        // inline template with no filter and no record when the guard has none.
        $guarded = $template + ['rules' => ['missing' => ['action' => 'unpublish']]];
        if (is_string($case['filter'])) {
            $guarded['source']['filter'] = $case['filter'];
            PublishWarnings::save('t-guarded', $guarded, ['insertedFilter' => $case['filter']]);
        }
        self::assertSame(
            $case['warningWithAlternative'],
            PublishWarnings::forJob('t-guarded', $guarded, true, true, $kind, $key),
        );
        self::assertNull(PublishWarnings::forJob('t-guarded', $guarded, false, true, $kind, $key));

        // A filter recorded as the wizard's that is no guard's own guards nothing.
        $recorded = $template + ['rules' => ['missing' => ['action' => 'unpublish']]];
        $recorded['source']['filter'] = "status = 'published'";
        PublishWarnings::save('t-recorded', $recorded, ['insertedFilter' => "status = 'published'"]);
        self::assertSame(['filterInserted' => true, 'dismissed' => false], PublishWarnings::of('t-recorded', $recorded));
        self::assertSame(
            $case['warningWithRecordedFilter'],
            PublishWarnings::forJob('t-recorded', $recorded, true, true, $kind, $key),
        );
    }
}
