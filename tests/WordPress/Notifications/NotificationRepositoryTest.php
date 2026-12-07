<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Notifications;

use FluxImporter\Notifications\NotificationRepository;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `fluximporter_notifications` (WordPress Task 27; EmDash Task 31 review, Minors 3 and 5): a schedule keeps its last
 * 20 launch alerts whole, a job its newest 20 records, and the records read as EmDash's `NotificationRecord`.
 */
final class NotificationRepositoryTest extends TestCase
{
    private const SCHEDULE = '0b6e1f8e-9999-4c4e-9a52-6c1b2f0d9a99';

    public function test_keeps_the_last_20_launch_alerts_whole(): void
    {
        $repo = new NotificationRepository($GLOBALS['wpdb']);
        // 24 alerts, each to 10 recipients, a minute apart.
        for ($n = 1; $n <= 24; $n++) {
            $repo->add(self::SCHEDULE, null, self::alert($n, 10));
        }

        $kept = $repo->forSchedule(self::SCHEDULE);

        self::assertCount(200, $kept);
        self::assertSame(self::alert(24, 10), array_slice($kept, 0, 10), 'newest first, its recipients in order');
        self::assertSame(self::alert(5, 10), array_slice($kept, -10), 'the oldest kept is whole');

        $repo->deleteSchedule(self::SCHEDULE);
        self::assertSame([], $repo->forSchedule(self::SCHEDULE));
    }

    public function test_keeps_a_jobs_newest_records_and_reads_them_since_an_ending(): void
    {
        $repo = new NotificationRepository($GLOBALS['wpdb']);
        $job = 987654;
        for ($n = 1; $n <= 3; $n++) {
            $repo->add(self::SCHEDULE, $job, self::alert($n, 10));
        }

        $kept = $repo->forJob($job);
        self::assertCount(NotificationRepository::JOB_KEPT, $kept);
        self::assertSame('r1@example.com', $kept[0]['to']);
        self::assertSame(self::alert(3, 10), array_slice($kept, -10));
        self::assertSame(self::alert(3, 10), $repo->forJob($job, self::at(3)), 'the latest ending\'s');
        self::assertSame([], $repo->forSchedule(self::SCHEDULE), 'a run\'s emails aren\'t the schedule\'s alerts');

        $repo->deleteJob($job);
        self::assertSame([], $repo->forJob($job));
    }

    /**
     * Alert `$n`'s records, one per recipient; the second failed.
     *
     * @return list<array{kind: string, to: string, at: string, ok: bool, error?: string}>
     */
    private static function alert(int $n, int $recipients): array
    {
        $records = [];
        for ($r = 1; $r <= $recipients; $r++) {
            $record = ['kind' => 'fetch_failed', 'to' => "r{$r}@example.com", 'at' => self::at($n), 'ok' => 2 !== $r];
            if (2 === $r) {
                $record['error'] = 'SMTP Error: Could not connect to host.';
            }
            $records[] = $record;
        }

        return $records;
    }

    private static function at(int $n): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', 1796600000 + 60 * $n);
    }
}
