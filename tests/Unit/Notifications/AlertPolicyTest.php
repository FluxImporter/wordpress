<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Notifications;

use FluxImporter\Notifications\AlertPolicy;
use PHPUnit\Framework\TestCase;

/**
 * When an alert goes (EmDash `notify.ts` `shouldAlert`, `launchAlertKind`, `runNoticeKind`): the first failure of a
 * kind after a success, and the pause; never a repeat of the same failure.
 */
final class AlertPolicyTest extends TestCase
{
    private const NOTIFY = ['recipients' => ['a@example.com'], 'summary' => 'problems'];

    public function test_alert_once_then_on_pause(): void
    {
        // No failure before it: the first one alerts.
        self::assertTrue(AlertPolicy::shouldAlert(null, AlertPolicy::FETCH_FAILED, false));
        $first = ['at' => '2026-12-07T06:00:00.000Z', 'outcome' => 'failed', 'errorCode' => 'HTTP_ERROR'];
        // The second, the same way: no alert.
        self::assertFalse(AlertPolicy::shouldAlert($first, AlertPolicy::FETCH_FAILED, false));
        // The third pauses the schedule: the pause alerts, whatever came before.
        self::assertTrue(AlertPolicy::shouldAlert($first, AlertPolicy::SCHEDULE_PAUSED, true));
        self::assertSame(AlertPolicy::SCHEDULE_PAUSED, AlertPolicy::launchAlertKind(null, true));
        self::assertSame(AlertPolicy::FETCH_FAILED, AlertPolicy::launchAlertKind(null, false));
        // A success in between (a launch that started a job) makes the next failure a first one.
        $started = ['at' => '2026-12-07T07:00:00.000Z', 'outcome' => 'started', 'jobId' => 4];
        self::assertTrue(AlertPolicy::shouldAlert($started, AlertPolicy::FETCH_FAILED, false));
    }

    public function test_no_alert_on_repeated_same_failure(): void
    {
        $syntax = ['outcome' => 'failed', 'errorCode' => 'SOURCE_ERROR', 'sourceCode' => 'csv_syntax'];
        self::assertSame(AlertPolicy::SOURCE_SYNTAX, AlertPolicy::launchKind($syntax));
        self::assertSame(AlertPolicy::SOURCE_SYNTAX, AlertPolicy::launchAlertKind('CSV_SYNTAX', false));
        self::assertSame(
            AlertPolicy::SOURCE_SYNTAX,
            AlertPolicy::launchAlertKind('source_syntax', true),
            'an unreadable source says so, even when it pauses',
        );
        self::assertFalse(AlertPolicy::shouldAlert($syntax, AlertPolicy::SOURCE_SYNTAX, false));
        // A failure of another kind is a first one of its kind.
        self::assertTrue(AlertPolicy::shouldAlert($syntax, AlertPolicy::FETCH_FAILED, false));
        $fetch = ['outcome' => 'failed', 'errorCode' => 'TIMEOUT'];
        self::assertSame(AlertPolicy::FETCH_FAILED, AlertPolicy::launchKind($fetch));
        self::assertTrue(AlertPolicy::shouldAlert($fetch, AlertPolicy::SOURCE_SYNTAX, false));
        self::assertFalse(AlertPolicy::shouldAlert($fetch, AlertPolicy::FETCH_FAILED, false));
    }

    public function test_run_notice_kind_follows_the_summary_setting(): void
    {
        $clean = ['status' => 'completed', 'counters' => ['created' => 2, 'failed' => 0], 'error' => null];
        $started = ['outcome' => 'started'];
        self::assertNull(AlertPolicy::runNoticeKind($clean, self::NOTIFY, $started, 'completed', false));
        self::assertSame('summary', AlertPolicy::runNoticeKind(
            $clean,
            ['recipients' => ['a@example.com'], 'summary' => 'always'],
            $started,
            'completed',
            false,
        ));
        self::assertNull(AlertPolicy::runNoticeKind(
            $clean,
            ['recipients' => ['a@example.com'], 'summary' => 'off'],
            $started,
            'completed',
            false,
        ));
        self::assertNull(AlertPolicy::runNoticeKind($clean, null, $started, 'completed', false), 'no one to tell');
        self::assertNull(AlertPolicy::runNoticeKind(
            $clean,
            ['recipients' => [], 'summary' => 'always'],
            $started,
            'completed',
            false,
        ));

        $oneFailed = ['counters' => ['created' => 1, 'failed' => 1]] + $clean;
        self::assertSame('summary', AlertPolicy::runNoticeKind($oneFailed, self::NOTIFY, $started, 'completed', false));
        self::assertSame('summary', AlertPolicy::runNoticeKind($clean, self::NOTIFY, $started, 'missing_refused', false));
        self::assertSame(
            'schedule_paused',
            AlertPolicy::runNoticeKind($clean, self::NOTIFY, $started, 'missing_refused', true),
            'the refusal pauses the schedule: the pause alert holds the summary',
        );
        self::assertTrue(AlertPolicy::isProblemRun(['status' => 'failed', 'counters' => []], 'failed'));
        self::assertFalse(AlertPolicy::isProblemRun($clean, 'empty_feed'));
    }

    public function test_run_alerts_replace_the_summary(): void
    {
        $tooFew = [
            'status' => 'failed',
            'counters' => [],
            'error' => ['code' => 'TOO_FEW_RECORDS', 'message' => 'The source has 3 records; this import needs at least 50'],
        ];
        $started = ['outcome' => 'started'];
        self::assertSame(
            AlertPolicy::TOO_FEW_RECORDS,
            AlertPolicy::runNoticeKind($tooFew, self::NOTIFY, $started, 'too_few_records', true),
        );
        $syntax = ['error' => ['code' => 'csv_syntax', 'message' => 'Unterminated quoted field']] + $tooFew;
        self::assertSame(
            AlertPolicy::SOURCE_SYNTAX,
            AlertPolicy::runNoticeKind($syntax, self::NOTIFY, $started, 'failed', true),
        );
        $failed = ['error' => ['code' => 'internal', 'message' => 'boom']] + $tooFew;
        self::assertSame(
            AlertPolicy::SCHEDULE_PAUSED,
            AlertPolicy::runNoticeKind($failed, self::NOTIFY, $started, 'failed', true),
        );
        // A schedule switched off meanwhile isn't paused by the run: its failure gets the summary.
        self::assertSame('summary', AlertPolicy::runNoticeKind($failed, self::NOTIFY, $started, 'failed', false));
    }
}
