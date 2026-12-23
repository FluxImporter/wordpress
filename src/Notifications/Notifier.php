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
 * `schedule_paused` kind of either, as on EmDash, where a pause always comes from a launch or a run. A scheduled job
 * that ends outside the schedule's launch (an administrator resumed it) is told through the runner's
 * `flux_importer/job_finished` (`runEnded()`), as EmDash finalizes every finished schedule job.
 *
 * Each send is recorded before it is made and settled after (Fix round 1): a request that dies mid-send never mails
 * that recipient again, and a run's ending is told only to recipients with no record of it yet, so the scheduler can
 * spread the sends over ticks.
 */
final class Notifier
{
    /** The most addresses a schedule emails (EmDash `NOTIFY_MAX_RECIPIENTS`, shared with WordPress). */
    public const MAX_RECIPIENTS = 10;

    /**
     * The time a send is given when the scheduler's unit has a budget: with less left, the rest waits for the next
     * unit. Below `StepBudget::MIN_SECONDS`, the least a unit gets, so each unit makes one send at least.
     */
    public const SEND_SECONDS = 3.0;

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
     * Tells the schedule's recipients about its job that just ended: an alert, a summary or nothing
     * (`AlertPolicy::runNoticeKind`). `$pause` is the reason when the run pauses the enabled schedule. Dry runs and
     * jobs no schedule launched never notify. Only recipients with no record of this ending are mailed, so a
     * finalization repeated after a lost write, or a request that died mid-send, tells no one twice.
     *
     * With `$seconds` (the scheduler's unit budget), a send starts only with `SEND_SECONDS` left: false says some
     * recipients wait for the next unit. True when every recipient is handled, or there is nothing to tell.
     * `$paused` says the run pauses the schedule without an alert (an administrator's cancel), so the email gives
     * no next run. Never throws.
     */
    public function jobFinished(int $jobId, ?string $pause = null, ?float $seconds = null, bool $paused = false): bool
    {
        $start = ($this->now)();
        try {
            $job = $this->jobs->find($jobId);
            if (null === $job || true === $job['dryRun']) {
                return true;
            }
            if ('schedule' !== $job['origin'] || 'import' !== $job['kind']) {
                return true;
            }
            $verdict = RunVerdict::of($job);
            $scheduleId = $job['scheduleId'];
            if (null === $verdict || ! is_string($scheduleId)) {
                return true;
            }
            $row = $this->schedules->find($scheduleId);
            if (null === $row || null === $row['notify']) {
                return true;
            }
            $finished = (string) ($job['finishedAt'] ?? $job['updatedAt']);
            $told = $this->notifications->forJob($jobId, $finished);
            $done = array_map(static fn (array $r): string => strtolower($r['to']), $told);
            $pending = array_values(array_filter(
                $row['notify']['recipients'],
                static fn (string $to): bool => ! in_array(strtolower($to), $done, true),
            ));
            if ([] === $pending) {
                return true;
            }
            $pausing = null !== $pause;
            $off = $pausing || $paused || ! $row['enabled'];
            // The kind this ending was first told as, so the rest get the same email.
            $kind = [] === $told
                ? AlertPolicy::runNoticeKind($job, $row['notify'], $row['lastLaunch'], $verdict['outcome'], $pausing)
                : $told[0]['kind'];
            if (null === $kind) {
                return true;
            }
            $slots = max(1, (int) ($job['stats']['childSlots'] ?? 1));
            $failed = (int) ($job['counters']['failed'] ?? 0) > 0 ? $this->failedRows($jobId, $slots) : [];
            $message = SummaryMessage::run($kind, $job, $row, self::site(), [
                'failedRows' => $failed,
                'source' => $this->sourceLabel((string) $row['sourceId']),
                'nextRunAt' => $off ? null : $row['nextRunAt'],
                'pause' => $pause,
                'paused' => $off,
            ]);
            $deadline = null === $seconds ? null : $start + $seconds;

            return $this->sendAll($scheduleId, $jobId, $pending, $kind, $message, $deadline);
        } catch (Throwable $e) {
            ($this->log)(sprintf('Flux Importer: scheduled job %d: notifying failed: %s', $jobId, $e->getMessage()));
            return true;
        }
    }

    /**
     * The runner's `flux_importer/job_finished` (once per run): a scheduled import's run that ended outside its
     * schedule's launch, which an administrator resumed, is told as any run is (Fix round 1, I1; EmDash `pump.ts`
     * finalizes every finished `origin: "schedule"` job). The schedule's own launch tells its job itself, with the
     * pause it makes. Never throws.
     *
     * @param int                  $jobId   The job whose run ended.
     * @param array<string, mixed> $summary The hook's summary: `origin`, `kind`, `schedule_id`.
     */
    public function runEnded(int $jobId, array $summary): void
    {
        try {
            $scheduleId = $summary['schedule_id'] ?? null;
            if ('schedule' !== ($summary['origin'] ?? null) || 'import' !== ($summary['kind'] ?? null)) {
                return;
            }
            if (! is_string($scheduleId)) {
                return;
            }
            $row = $this->schedules->find($scheduleId);
            if (null === $row || $jobId === (int) ($row['current']['jobId'] ?? 0)) {
                return;
            }
            $this->jobFinished($jobId);
        } catch (Throwable $e) {
            ($this->log)(sprintf('Flux Importer: scheduled job %d: notifying failed: %s', $jobId, $e->getMessage()));
        }
    }

    /**
     * Alerts the schedule's recipients about a launch that made no job, on the first failure of its kind and when it
     * paused the schedule, and records the emails on the schedule. `$code` is the launch's error code (never its
     * message, which can name hosts and URLs); `$previous` the most recent failed launch in the current run of failures
     * (null for none); `$pause` the reason when this launch paused the schedule; `$sourceCode` the reader's code when
     * the source could not be read. Never throws.
     *
     * @param string                    $scheduleId The schedule whose launch failed.
     * @param string                    $code       The launch's error code.
     * @param array<string, mixed>|null $previous   The most recent failed launch in the current run of failures.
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
                'paused' => ! $row['enabled'],
            ]);
            $this->sendAll($scheduleId, null, $notify['recipients'], $kind, $message, null);
        } catch (Throwable $e) {
            ($this->log)(sprintf('Flux Importer: schedule %s: alerting failed: %s', $scheduleId, $e->getMessage()));
        }
    }

    /**
     * Fix round 1 (M4): a job step that threw paused the schedule `$pause` with the job unfinished, so there is no
     * run to tell; the recipients get the pause alert, recorded on the job. Never throws.
     */
    public function stepCrashed(string $scheduleId, int $jobId, string $pause): void
    {
        try {
            $row = $this->schedules->find($scheduleId);
            $notify = $row['notify'] ?? null;
            if (null === $row || ! is_array($notify) || [] === $notify['recipients']) {
                return;
            }
            $message = SummaryMessage::launch(AlertPolicy::SCHEDULE_PAUSED, $row, self::site(), [
                'code' => 'JOB_FAILED',
                'at' => Scheduler::iso(($this->now)()),
                'pause' => $pause,
                'failures' => 0,
                'failuresToPause' => Scheduler::LAUNCH_FAILURES_TO_PAUSE,
                'source' => $this->sourceLabel((string) $row['sourceId']),
                'nextRunAt' => null,
                'paused' => true,
                'stopped' => true,
            ]);
            $this->sendAll($scheduleId, $jobId, $notify['recipients'], AlertPolicy::SCHEDULE_PAUSED, $message, null);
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
     * Sends `$message` to each recipient, one `wp_mail()` each, recording each send before it is made and settling it
     * after. With `$deadline`, a send starts only with `SEND_SECONDS` left; false when some are left for later.
     * Never throws from the mailer: a throw is the send's error.
     *
     * @param string                               $scheduleId The schedule the email is about.
     * @param int|null                             $jobId      The job, or null for a launch that made none.
     * @param list<string>                         $recipients Who is mailed, in order.
     * @param string                               $kind       The `AlertPolicy` kind of the email.
     * @param array{subject: string, text: string} $message    The email.
     * @param float|null                           $deadline   When sends stop starting, on the notifier's clock.
     */
    private function sendAll(
        string $scheduleId,
        ?int $jobId,
        array $recipients,
        string $kind,
        array $message,
        ?float $deadline
    ): bool {
        $at = Scheduler::iso(($this->now)());
        foreach ($recipients as $to) {
            if (null !== $deadline && $deadline - ($this->now)() < self::SEND_SECONDS) {
                return false;
            }
            $id = $this->notifications->begin(
                $scheduleId,
                $jobId,
                $kind,
                $to,
                $at,
                __('The email may not have been sent: sending was cut short', 'flux-importer'),
            );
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
            $said = SummaryMessage::cut(SummaryMessage::oneLine((string) $error), 200);
            $this->notifications->settle(
                $id,
                $ok,
                $ok ? null : ('' === $said ? __('The email could not be sent', 'flux-importer') : $said),
            );
        }

        return true;
    }

    /**
     * The job's first failed rows: key, seq and errors (EmDash `failedRows`). `seq` is the record's position read; a
     * job of a template with children keeps `$slots` row seqs a record (parity slice 15).
     *
     * @return list<array{key: ?string, seq: int, message: string}>
     */
    private function failedRows(int $jobId, int $slots = 1): array
    {
        $rows = $this->records->page($jobId, -1, SummaryMessage::FAILED_ROWS_LISTED, RecordRow::FAILED);

        return array_map(static fn (RecordRow $row): array => [
            'key' => null === $row->sourceKey || '' === $row->sourceKey ? null : $row->sourceKey,
            'seq' => intdiv($row->seq, $slots),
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
