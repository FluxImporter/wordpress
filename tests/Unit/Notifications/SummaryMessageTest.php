<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Notifications;

use FluxImporter\Notifications\SummaryMessage;
use PHPUnit\Framework\TestCase;

/**
 * The emails' text (EmDash `notify.ts` `summaryMessage`, `runMessage`, `launchMessage`): the earlier proposal's
 * digest in plain text, with the same subjects and lines as EmDash.
 */
final class SummaryMessageTest extends TestCase
{
    private const SITE = ['name' => 'Shop', 'admin' => 'https://shop.example/wp-admin/admin.php'];

    private const SCHEDULE = ['id' => 'S1', 'name' => 'Brooklands courses'];

    public function test_follows_the_digest(): void
    {
        $job = self::job(['counters' => ['created' => 1, 'updated' => 5, 'unchanged' => 335, 'failed' => 1]]);

        $message = SummaryMessage::run('summary', $job, self::SCHEDULE, self::SITE, [
            'failedRows' => [['key' => 'EXT-4821', 'seq' => 4, 'message' => 'start_date: Required']],
            'source' => 'Courses feed (api.example.ac.uk)',
            'nextRunAt' => '2026-05-02T06:00:00.000Z',
        ]);

        self::assertSame('Import report: Brooklands courses · Shop · 01 May 2026', $message['subject']);
        self::assertSame(implode("\n", [
            'Brooklands courses finished an import at 01 May 2026 06:15 UTC: completed.',
            '',
            'Summary:',
            '  Created: 1',
            '  Updated: 5',
            '  Unchanged: 335',
            '  Failed: 1',
            '',
            'Failed rows:',
            '  - EXT-4821: start_date: Required',
            '',
            'Source: Courses feed (api.example.ac.uk)',
            'Next run: 02 May 2026 06:00 UTC',
            'Open the import: https://shop.example/wp-admin/admin.php?page=flux-importer&tab=jobs&job=12',
            '',
        ]), $message['text']);
    }

    public function test_hides_zero_counts_and_reads_no_changes(): void
    {
        $message = SummaryMessage::run('summary', self::job(), self::SCHEDULE, self::SITE);

        self::assertStringContainsString("Summary:\n  No changes\n", $message['text']);
        self::assertStringContainsString("Next run: not scheduled\n", $message['text']);
        self::assertDoesNotMatchRegularExpression('/<[a-z]/i', $message['text'], 'plain text, no HTML');

        $some = SummaryMessage::run('summary', self::job(['counters' => [
            'created' => 0,
            'updated' => 2,
            'unchanged' => 0,
            'failed' => 0,
            'removed' => 3,
        ]]), self::SCHEDULE, self::SITE);
        self::assertStringContainsString("Summary:\n  Updated: 2\n  Removed: 3\n\n", $some['text']);
        self::assertStringNotContainsString('Created', $some['text']);
        self::assertStringNotContainsString('No changes', $some['text']);
    }

    public function test_lists_at_most_10_failed_rows(): void
    {
        $rows = [];
        for ($i = 0; $i < 12; $i++) {
            $rows[] = ['key' => 0 === $i ? null : 'SKU-' . $i, 'seq' => $i, 'message' => "title: Required\nnow"];
        }
        $job = self::job(['counters' => ['created' => 3, 'failed' => 12]]);

        $text = SummaryMessage::run('summary', $job, self::SCHEDULE, self::SITE, ['failedRows' => $rows])['text'];

        self::assertStringContainsString("Failed rows:\n  - record 1: title: Required now\n  - SKU-1: ", $text);
        self::assertStringContainsString("  - SKU-9: title: Required now\n  and 2 more\n", $text);
        self::assertStringNotContainsString('SKU-10', $text);
        self::assertSame(10, substr_count($text, '  - '));
    }

    public function test_alerts_lead_with_the_problem_and_keep_no_engine_message(): void
    {
        $tooFew = self::job([
            'status' => 'failed',
            'error' => ['code' => 'TOO_FEW_RECORDS', 'message' => 'The source has 3 records; this import needs at least 50'],
        ]);
        $message = SummaryMessage::run('too_few_records', $tooFew, self::SCHEDULE, self::SITE, [
            'pause' => 'too_few_records',
        ]);

        self::assertSame(
            'Import problem: Brooklands courses · Shop · the source had too few records',
            $message['subject'],
        );
        self::assertStringStartsWith(implode("\n", [
            'The import stopped before changing anything: the source had too few records.',
            'The schedule paused itself: the source had too few records. It runs again once an administrator'
            . ' switches it on under Flux Importer → Imports → Schedules.',
            '',
            'Brooklands courses finished an import at 01 May 2026 06:15 UTC: stopped, the source had too few records.',
            'Error: the source had fewer records than this import needs (TOO_FEW_RECORDS). The source has 3 records;'
            . ' this import needs at least 50.',
        ]), $message['text']);
        self::assertStringContainsString('Next run: none while the schedule is paused', $message['text']);

        // An engine message can hold a URL with a token, a host or an address: only the code and a fixed sentence go.
        $leaky = self::job(['status' => 'failed', 'error' => [
            'code' => 'internal',
            'message' => 'fetch https://api.example.com/v2/items?token=s3cr3t failed for admin@corp.example',
        ]]);
        $text = SummaryMessage::run('schedule_paused', $leaky, self::SCHEDULE, self::SITE, ['pause' => 'job_failed'])['text'];
        self::assertStringContainsString(
            'Error: the import stopped after repeated unexpected errors (internal).',
            $text,
        );
        foreach (['s3cr3t', 'api.example.com', 'token=', 'admin@corp.example'] as $leak) {
            self::assertStringNotContainsString($leak, $text);
        }
        $odd = self::job(['status' => 'failed', 'error' => ['code' => 'https://x.example/?k=v', 'message' => 'boom']]);
        self::assertStringContainsString(
            "Error: the import stopped with an error.\n",
            SummaryMessage::run('summary', $odd, self::SCHEDULE, self::SITE)['text'],
        );
    }

    public function test_launch_alert_says_what_failed_and_when_it_pauses(): void
    {
        $message = SummaryMessage::launch('fetch_failed', self::SCHEDULE, self::SITE, [
            'code' => 'HTTP_ERROR',
            'at' => '2026-05-01T06:00:00.000Z',
            'failures' => 1,
            'failuresToPause' => 3,
            'source' => 'Courses feed (api.example.ac.uk)',
            'nextRunAt' => '2026-05-02T06:00:00.000Z',
        ]);

        self::assertSame('Import problem: Brooklands courses · Shop · the feed could not be fetched', $message['subject']);
        self::assertSame(implode("\n", [
            'Brooklands courses could not start an import at 01 May 2026 06:00 UTC.',
            'Problem: the feed could not be fetched (HTTP_ERROR).',
            'It tries again at its next run. After 3 failures in a row it pauses (1 so far).',
            '',
            'Source: Courses feed (api.example.ac.uk)',
            'Next run: 02 May 2026 06:00 UTC',
            'Open the schedules: https://shop.example/wp-admin/admin.php?page=flux-importer&tab=schedules',
            '',
        ]), $message['text']);

        $paused = SummaryMessage::launch('schedule_paused', ['name' => "Two\nlines"] + self::SCHEDULE, self::SITE, [
            'code' => 'SOURCE_NOT_FOUND',
            'at' => '2026-05-01T06:00:00.000Z',
            'pause' => 'source_gone',
            'failures' => 0,
            'failuresToPause' => 3,
            'nextRunAt' => null,
        ]);
        self::assertSame('Import problem: Two lines · Shop · the schedule paused', $paused['subject']);
        self::assertStringContainsString(
            "Problem: the import could not be started (SOURCE_NOT_FOUND).\nThe schedule paused itself: its source was"
            . ' deleted.',
            $paused['text'],
        );
        self::assertStringContainsString('Next run: none while the schedule is paused', $paused['text']);
    }

    public function test_plurals_and_pause_words(): void
    {
        // Fix round 1 (M2, M3): plural forms, and words for a pause after a streak of unreadable sources.
        $one = SummaryMessage::launch('source_syntax', self::SCHEDULE, self::SITE, [
            'code' => 'SOURCE_ERROR',
            'at' => '2026-05-01T06:00:00.000Z',
            'failures' => 1,
            'failuresToPause' => 1,
            'nextRunAt' => null,
        ]);
        self::assertStringContainsString('After 1 failure in a row it pauses (1 so far).', $one['text']);

        $paused = SummaryMessage::launch('source_syntax', self::SCHEDULE, self::SITE, [
            'code' => 'SOURCE_ERROR',
            'at' => '2026-05-01T06:00:00.000Z',
            'pause' => 'source_unreadable',
            'failures' => 3,
            'failuresToPause' => 3,
            'nextRunAt' => null,
        ]);
        self::assertStringContainsString(
            'The schedule paused itself: the source could not be read several times in a row.',
            $paused['text'],
        );
        $unknown = SummaryMessage::launch('schedule_paused', self::SCHEDULE, self::SITE, [
            'code' => 'X',
            'at' => '2026-05-01T06:00:00.000Z',
            'pause' => 'from_the_future',
            'failures' => 0,
            'failuresToPause' => 3,
            'nextRunAt' => null,
        ]);
        self::assertStringContainsString(
            'The schedule paused itself: for a reason this version does not know.',
            $unknown['text'],
        );
    }

    /**
     * A finished scheduled job as `JobRepository` reads it.
     *
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private static function job(array $patch = []): array
    {
        return $patch + [
            'id' => 12,
            'status' => 'completed',
            'counters' => [],
            'error' => null,
            'cursor' => ['offset' => 10, 'seq' => 3],
            'stats' => [],
            'finishedAt' => '2026-05-01T06:15:00.000Z',
            'updatedAt' => '2026-05-01T06:15:00.000Z',
        ];
    }
}
