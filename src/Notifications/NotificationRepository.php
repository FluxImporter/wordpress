<?php

declare(strict_types=1);

namespace FluxImporter\Notifications;

use wpdb;

// The plugin's own table: nothing to cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * `fluximporter_notifications` (database version 16, WordPress Task 27): one row per email sent to one recipient,
 * `{job_id?, schedule_id, kind, recipient, sent_at, ok, error?}`. A run's emails name its job; an alert about a launch
 * that made no job names none and is the schedule's (EmDash keeps these on the job and on the schedule row).
 *
 * A record reads as EmDash's `NotificationRecord`: `{kind, to, at, ok, error?}`, `at` in ISO 8601 UTC. One alert is
 * the records with the same `at` and `kind`.
 *
 * @phpstan-type Record array{kind: string, to: string, at: string, ok: bool, error?: string}
 */
final class NotificationRepository
{
    public const TABLE_SUFFIX = 'fluximporter_notifications';

    /** Alerts about launches that made no job, kept per schedule, each whole (EmDash `NOTIFICATIONS_KEPT`). */
    public const ALERTS_KEPT = 20;

    /** Records kept per job: two endings' worth (EmDash `JOB_NOTIFICATIONS_KEPT`). */
    public const JOB_KEPT = 2 * Notifier::MAX_RECIPIENTS;

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Saves the records of one email, sent to each recipient at the same time, then keeps the newest: a job's last
     * `JOB_KEPT` records, or a schedule's last `ALERTS_KEPT` alerts.
     *
     * @param string       $scheduleId The schedule the email was about.
     * @param int|null     $jobId      Null for an alert about a launch that made no job.
     * @param list<Record> $records
     */
    public function add(string $scheduleId, ?int $jobId, array $records): void
    {
        foreach ($records as $record) {
            $this->wpdb->insert($this->table(), [
                'job_id' => $jobId,
                'schedule_id' => $scheduleId,
                'kind' => $record['kind'],
                'recipient' => $record['to'],
                'sent_at' => gmdate('Y-m-d H:i:s', (int) strtotime($record['at'])),
                'ok' => $record['ok'] ? 1 : 0,
                'error' => $record['error'] ?? null,
            ]);
        }
        null === $jobId ? $this->pruneSchedule($scheduleId) : $this->pruneJob($jobId);
    }

    /**
     * Records one send before it is made (Fix round 1, I2): it reads as not sent, with `$cutShort` as its error, until
     * `settle()` says how it went. A request that dies mid-send leaves it so, and the recipient is never mailed
     * twice for the same ending. Returns the record's id.
     */
    public function begin(
        string $scheduleId,
        ?int $jobId,
        string $kind,
        string $to,
        string $at,
        string $cutShort = 'The email may not have been sent: sending was cut short'
    ): int {
        $this->wpdb->insert($this->table(), [
            'job_id' => $jobId,
            'schedule_id' => $scheduleId,
            'kind' => $kind,
            'recipient' => $to,
            'sent_at' => gmdate('Y-m-d H:i:s', (int) strtotime($at)),
            'ok' => 0,
            'error' => $cutShort,
        ]);
        $id = (int) $this->wpdb->insert_id;
        null === $jobId ? $this->pruneSchedule($scheduleId) : $this->pruneJob($jobId);

        return $id;
    }

    /**
     * How the send `begin()` recorded went.
     */
    public function settle(int $id, bool $ok, ?string $error): void
    {
        $this->wpdb->update(
            $this->table(),
            ['ok' => $ok ? 1 : 0, 'error' => $ok ? null : $error],
            ['id' => $id],
            ['%d', '%s'],
            ['%d'],
        );
    }

    /**
     * The job's records, oldest first; with `$since`, only those sent at or after it.
     *
     * @return list<Record>
     */
    public function forJob(int $jobId, ?string $since = null): array
    {
        $t = $this->table();
        $sql = null === $since
            // @phpstan-ignore argument.type
            ? $this->wpdb->prepare("SELECT * FROM {$t} WHERE job_id = %d ORDER BY id ASC", $jobId)
            : $this->wpdb->prepare(
                // @phpstan-ignore argument.type
                "SELECT * FROM {$t} WHERE job_id = %d AND sent_at >= %s ORDER BY id ASC",
                $jobId,
                gmdate('Y-m-d H:i:s', (int) strtotime($since)),
            );

        return $this->read((string) $sql);
    }

    /**
     * The schedule's alerts about launches that made no job, newest first, each alert's recipients in their order.
     *
     * @return list<Record>
     */
    public function forSchedule(string $scheduleId): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE schedule_id = %s AND job_id IS NULL ORDER BY sent_at DESC, id ASC",
            $scheduleId,
        );

        return $this->read((string) $sql);
    }

    /**
     * Each job's records, by job (the run log's jobs, at most a few).
     *
     * @param  list<int> $jobIds
     * @return array<int, list<Record>>
     */
    public function forJobs(array $jobIds): array
    {
        $byJob = [];
        foreach ($jobIds as $id) {
            $byJob[$id] = $this->forJob($id);
        }

        return $byJob;
    }

    public function deleteJob(int $jobId): void
    {
        $this->wpdb->delete($this->table(), ['job_id' => $jobId], ['%d']);
    }

    /**
     * Deletes the schedule's own alerts (its jobs keep theirs until retention deletes the jobs).
     */
    public function deleteSchedule(string $scheduleId): void
    {
        $t = $this->table();
        $sql = "DELETE FROM {$t} WHERE schedule_id = %s AND job_id IS NULL";
        // @phpstan-ignore argument.type
        $this->wpdb->query((string) $this->wpdb->prepare($sql, $scheduleId));
    }

    private function pruneJob(int $jobId): void
    {
        $t = $this->table();
        $keep = $this->wpdb->get_var((string) $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT id FROM {$t} WHERE job_id = %d ORDER BY id DESC LIMIT 1 OFFSET %d",
            $jobId,
            self::JOB_KEPT - 1,
        ));
        if (is_numeric($keep)) {
            $this->wpdb->query((string) $this->wpdb->prepare(
                // @phpstan-ignore argument.type
                "DELETE FROM {$t} WHERE job_id = %d AND id < %d",
                $jobId,
                (int) $keep,
            ));
        }
    }

    /**
     * Keeps the newest `ALERTS_KEPT` alerts whole: an alert is never cut short of some of its recipients.
     */
    private function pruneSchedule(string $scheduleId): void
    {
        $t = $this->table();
        $oldest = $this->wpdb->get_row((string) $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT sent_at, kind FROM {$t} WHERE schedule_id = %s AND job_id IS NULL GROUP BY sent_at, kind"
            . ' ORDER BY sent_at DESC LIMIT 1 OFFSET %d',
            $scheduleId,
            self::ALERTS_KEPT - 1,
        ), ARRAY_A);
        if (is_array($oldest)) {
            $this->wpdb->query((string) $this->wpdb->prepare(
                // @phpstan-ignore argument.type
                "DELETE FROM {$t} WHERE schedule_id = %s AND job_id IS NULL AND sent_at < %s",
                $scheduleId,
                (string) $oldest['sent_at'],
            ));
        }
    }

    /**
     * @return list<Record>
     */
    private function read(string $sql): array
    {
        $rows = $this->wpdb->get_results($sql, ARRAY_A);
        $records = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $record = [
                'kind' => (string) $row['kind'],
                'to' => (string) $row['recipient'],
                'at' => gmdate('Y-m-d\TH:i:s.000\Z', (int) strtotime($row['sent_at'] . ' UTC')),
                'ok' => 1 === (int) $row['ok'],
            ];
            if (is_string($row['error'] ?? null) && '' !== $row['error']) {
                $record['error'] = $row['error'];
            }
            $records[] = $record;
        }

        return $records;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
