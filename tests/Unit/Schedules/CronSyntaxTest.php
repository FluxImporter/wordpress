<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use DateTimeImmutable;
use DateTimeZone;
use FluxImporter\Schedules\CronSyntax;
use PHPUnit\Framework\TestCase;

/**
 * EmDash's schedule expressions (spec C3, C4): `cronProblem` and croner's next runs, over the shared fixture
 * `cron-cases.json` (emdash `docs/shared/fixtures/`).
 */
final class CronSyntaxTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/cron-cases.json';

    public function test_matches_emdash_cases(): void
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURE), true);
        self::assertIsArray($cases);
        self::assertGreaterThan(80, count($cases));
        $runs = 0;
        foreach ($cases as $case) {
            $cron = (string) $case['cron'];
            $label = (string) json_encode($cron);
            self::assertSame($case['problem'], CronSyntax::problem($cron), $label);
            if (null !== $case['problem']) {
                self::assertNull(CronSyntax::next($cron, 0.0), $label . ' has no run');
                continue;
            }
            foreach ($case['runs'] as $run) {
                $at = self::seconds((string) $run['from']);
                $next = [];
                foreach ($run['next'] as $unused) {
                    $at = CronSyntax::next($cron, $at);
                    self::assertNotNull($at, $label . ' from ' . $run['from']);
                    $next[] = gmdate('Y-m-d\TH:i:s.000\Z', $at);
                    $at = (float) $at;
                    unset($unused);
                }
                self::assertSame($run['next'], $next, $label . ' from ' . $run['from']);
                $runs += count($next);
            }
        }
        self::assertGreaterThan(500, $runs);
    }

    public function test_aliases_and_the_rule_are_emdash_s(): void
    {
        self::assertSame(256, CronSyntax::CRON_MAX_LENGTH);
        self::assertSame(['@hourly', '@daily', '@weekly', '@monthly', '@yearly'], CronSyntax::CRON_ALIASES);
        self::assertSame(
            'Use five cron fields (minute, hour, day of month, month, day of week) or @hourly, @daily, @weekly, '
            . '@monthly or @yearly; times are UTC',
            CronSyntax::CRON_RULE,
        );
        self::assertSame('The schedule is not valid UTF-8', CronSyntax::problem("0 3 * * \xff"));
    }

    private static function seconds(string $iso): float
    {
        $date = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.v\Z', $iso, new DateTimeZone('UTC'));
        self::assertNotFalse($date, $iso);

        return (float) $date->format('U.u');
    }
}
