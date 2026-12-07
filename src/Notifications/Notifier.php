<?php

declare(strict_types=1);

namespace FluxImporter\Notifications;

use Closure;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Schedules\RunVerdict;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use Throwable;
use WP_Error;

/**
 * Run notifications (WordPress Task 27; EmDash `plugin/notify.ts`, Task 31): a schedule's recipients get a summary of
 * its runs (every run, or only one that went wrong) and alerts when a launch fails, the source can't be read or has
 * too few records, or the schedule pauses itself (`AlertPolicy`). Each email is one plain-text `wp_mail()` per
 * recipient, so no one sees the other addresses. Every send is recorded (`NotificationRepository`); one that fails,
 * from `wp_mail()`'s `false`, the `wp_mail_failed` error or a throw, is recorded with its error and never fails the
 * job, the launch or the schedule.
 *
 * The scheduler calls it: `jobFinished()` when its launch's job ends (EmDash's pump finalization), before the run is
 * recorded on the schedule, and `launchFailed()` when a launch made no job. A schedule pausing itself is the
 * `schedule_paused` kind of either, as on EmDash, where a pause always comes from a launch or a run.
 */
final class Notifier
{
    /** The most addresses a schedule emails (EmDash `NOTIFY_MAX_RECIPIENTS`, shared with WordPress). */
    public const MAX_RECIPIENTS = 10;

    /** @var Closure(): float */
    private readonly Closure $now;

    /** @var Closure(string): void */
    private readonly Closure $log;

    /**
     * @param ScheduleRepository           $schedules     The schedules, for their names and `notify`.
     * @param JobRepository                $jobs          The jobs, for a finished run.
     * @param RecordRepository             $records       The run's records, for its failed rows.
     * @param SourceRepository             $sources       The sources, for the source's label.
     * @param NotificationRepository       $notifications Where each email is recorded.
     * @param (Closure(): float)|null      $now The clock, in seconds.
     * @param (Closure(string): void)|null $log Where an unexpected error's message goes; PHP's error log by default.
     */
    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly SourceRepository $sources,
        private readonly NotificationRepository $notifications,
        ?Closure $now = null,
        ?Closure $log = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->log = $log ?? static function (string $line): void {
            error_log($line); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        };
    }

    /**
     * Tells the schedule's recipients about its launch's job that just ended: an alert, a summary or nothing
     * (`AlertPolicy::runNoticeKind`). `$pause` is the reason when the run pauses the enabled schedule. Dry runs and
     * jobs no schedule launched never notify; a finalization repeated after a lost write finds the records of this
     * ending and sends nothing again. Never throws.
     */
    public function jobFinished(int $jobId, ?string $pause = null): void
    {
        try {
            $job = $this->jobs->find($jobId);
            if (null === $job || true === $job['dryRun']) {
                return;
            }
            if ('schedule' !== $job['origin'] || 'import' !== $job['kind']) {
                return;
            }
            $verdict = RunVerdict::of($job);
            $scheduleId = $job['scheduleId'];
            if (null === $verdict || ! is_string($scheduleId)) {
                return;
            }
            $finished = (string) ($job['finishedAt'] ?? $job['updatedAt']);
            if ([] !== $this->notifications->forJob($jobId, $finished)) {
                return;
            }
            $row = $this->schedules->find($scheduleId);
            if (null === $row) {
                return;
            }
            $pausing = null !== $pause;
            $kind = AlertPolicy::runNoticeKind($job, $row['notify'], $row['lastLaunch'], $verdict['outcome'], $pausing);
            if (null === $kind || null === $row['notify']) {
                return;
            }
            $failed = (int) ($job['counters']['failed'] ?? 0) > 0 ? $this->failedRows($jobId) : [];
            $message = SummaryMessage::run($kind, $job, $row, self::site(), [
                'failedRows' => $failed,
                'source' => $this->sourceLabel((string) $row['sourceId']),
                'nextRunAt' => $pausing || ! $row['enabled'] ? null : $row['nextRunAt'],
                'pause' => $pause,
            ]);
            $records = $this->sendAll($row['notify']['recipients'], $kind, $message);
            $this->notifications->add($scheduleId, $jobId, $records);
        } catch (Throwable $e) {
            ($this->log)(sprintf('Flux Importer: scheduled job %d: notifying failed: %s', $jobId, $e->getMessage()));
        }
    }

    /**
     * Alerts the schedule's recipients about a launch that made no job, on the first failure of its kind and when it
     * paused the schedule, and records the emails on the schedule. `$code` is the launch's error code (never its
     * message, which can name hosts and URLs); `$previous` the failed launch the current run of failures began with
     * (null for none); `$pause` the reason when this launch paused the schedule; `$sourceCode` the reader's code when
     * the source could not be read. Never throws.
     *
     * @param string                    $scheduleId The schedule whose launch failed.
     * @param string                    $code       The launch's error code.
     * @param array<string, mixed>|null $previous   The failed launch the current run of failures began with.
     * @param string|null               $pause      Why this launch paused the schedule; null when it did not.
     * @param string|null               $sourceCode The reader's code when the source could not be read.
     */
    public function launchFailed(
        string $scheduleId,
        string $code,
        ?array $previous,
        ?string $pause,
        ?string $sourceCode = null
    ): void {
        try {
            $row = $this->schedules->find($scheduleId);
            $notify = $row['notify'] ?? null;
            if (null === $row || ! is_array($notify) || [] === $notify['recipients']) {
                return;
            }
            $pausing = null !== $pause;
            $kind = AlertPolicy::launchAlertKind($sourceCode, $pausing);
            if (! AlertPolicy::shouldAlert($previous, $kind, $pausing)) {
                return;
            }
            $message = SummaryMessage::launch($kind, $row, self::site(), [
                'code' => $code,
                'at' => Scheduler::iso(($this->now)()),
                'pause' => $pause,
                'failures' => (int) $row['launchFailures'],
                'failuresToPause' => Scheduler::LAUNCH_FAILURES_TO_PAUSE,
                'source' => $this->sourceLabel((string) $row['sourceId']),
                'nextRunAt' => $row['enabled'] ? $row['nextRunAt'] : null,
            ]);
            $this->notifications->add($scheduleId, null, $this->sendAll($notify['recipients'], $kind, $message));
        } catch (Throwable $e) {
            ($this->log)(sprintf('Flux Importer: schedule %s: alerting failed: %s', $scheduleId, $e->getMessage()));
        }
    }

    /**
     * The source's name and host (never its URL, which can carry a token), or its kind for a provider's source; null
     * when it is gone (EmDash `sourceLabel`).
     */
    public function sourceLabel(string $sourceId): ?string
    {
        $source = $this->sources->find($sourceId);
        if (null === $source) {
            return null;
        }
        $kind = (string) ($source['kind'] ?? UrlProvider::KIND);
        $where = UrlProvider::KIND === $kind
            ? (string) wp_parse_url((string) ($source['url'] ?? ''), PHP_URL_HOST)
            : $kind;
        $name = (string) ($source['name'] ?? '');

        return '' === $where ? $name : sprintf('%s (%s)', $name, $where);
    }

    /**
     * Sends `$message` to each recipient, one `wp_mail()` each, and returns each one's record. Never throws.
     *
     * @param  list<string>                         $recipients
     * @param  string                               $kind       The `AlertPolicy` kind of the email.
     * @param  array{subject: string, text: string} $message
     * @return list<array{kind: string, to: string, at: string, ok: bool, error?: string}>
     */
    private function sendAll(array $recipients, string $kind, array $message): array
    {
        $at = Scheduler::iso(($this->now)());
        $records = [];
        foreach ($recipients as $to) {
            $error = null;
            $listen = static function (WP_Error $e) use (&$error): void {
                $error = $e->get_error_message();
            };
            add_action('wp_mail_failed', $listen);
            try {
                $ok = true === wp_mail($to, $message['subject'], $message['text'], [
                    'Content-Type: text/plain; charset=UTF-8',
                ]);
            } catch (Throwable $e) {
                $ok = false;
                $error = $e->getMessage();
            } finally {
                remove_action('wp_mail_failed', $listen);
            }
            $record = ['kind' => $kind, 'to' => $to, 'at' => $at, 'ok' => $ok];
            if (! $ok) {
                $said = SummaryMessage::cut(SummaryMessage::oneLine((string) $error), 200);
                $record['error'] = '' === $said ? 'The email could not be sent' : $said;
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * The job's first failed rows: key, seq and errors (EmDash `failedRows`).
     *
     * @return list<array{key: ?string, seq: int, message: string}>
     */
    private function failedRows(int $jobId): array
    {
        $rows = $this->records->page($jobId, -1, SummaryMessage::FAILED_ROWS_LISTED, RecordRow::FAILED);

        return array_map(static fn (RecordRow $row): array => [
            'key' => null === $row->sourceKey || '' === $row->sourceKey ? null : $row->sourceKey,
            'seq' => $row->seq,
            'message' => implode('; ', array_map(
                static fn (array $e): string => isset($e['field']) ? $e['field'] . ': ' . $e['message'] : $e['message'],
                $row->errors,
            )),
        ], $rows);
    }

    /**
     * The site's name and the URL of `wp-admin/admin.php`, which the links use.
     *
     * @return array{name: string, admin: string}
     */
    private static function site(): array
    {
        return [
            'name' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            'admin' => admin_url('admin.php'),
        ];
    }
}
