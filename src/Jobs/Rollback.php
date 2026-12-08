<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;

/**
 * Rolling back a real import (spec R10, R11, R14; EmDash `createRollback`): `plan()` counts what a rollback would do
 * through a dry rollback; `start()` creates the real rollback job, which the caller steps, marks the import rolled back
 * and pauses its schedule.
 */
final class Rollback
{
    /** How often `start()` tries to mark the import before it gives up. */
    private const MARK_ATTEMPTS = 5;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly JobRunner $runner,
        private readonly Journal $journal,
        private readonly ScheduleRepository $schedules
    ) {
    }

    /**
     * A dry rollback of the import, stepped to its end: what the real one would do. It changes nothing and fires no
     * hook.
     *
     * @throws JobException `job_not_found`, or `invalid_transition` when the import can't be rolled back.
     */
    public function plan(int $jobId): RollbackPlan
    {
        $id = $this->dry($jobId);
        $this->runner->runToEnd($id);

        return RollbackPlan::ofJob((array) $this->jobs->find($id));
    }

    /**
     * A dry rollback of the import, created and not yet stepped (the rollback dialog steps it).
     *
     * @throws JobException `job_not_found`, or `invalid_transition` when the import can't be rolled back.
     */
    public function dry(int $jobId, string $origin = 'api'): int
    {
        return $this->create($jobId, true, $origin);
    }

    /**
     * The real rollback of the import: its job, created and not yet stepped; the caller or the tick steps it.
     *
     * @param  string $origin `api`, `cli` or `wizard`.
     * @throws JobException `job_not_found`, or `invalid_transition` when the import can't be rolled back.
     */
    public function start(int $jobId, string $origin = 'api'): int
    {
        // Held `paused` until the import names it, so the tick's background steps (Ruling 31) never take it up before.
        $id = $this->create($jobId, false, $origin);
        for ($attempt = 0; $attempt < self::MARK_ATTEMPTS; ++$attempt) {
            $import = $this->jobs->find($jobId);
            if (null !== $import && (int) ($import['stats']['rolledBackBy'] ?? 0) === $id) {
                // Continue adopted it meanwhile (Ruling 34), and paused the schedule.
                return $id;
            }
            $refusal = null === $import ? 'The import is gone' : self::refusal($import);
            if (null !== $refusal || null === $import) {
                $this->jobs->delete($id);
                self::refuse($refusal ?? 'The import is gone', $import);
            }
            $stats = ['rolledBackBy' => $id] + $import['stats'];
            if ($this->jobs->writeAt($jobId, (int) $import['version'], ['stats' => $stats])) {
                $this->pauseSchedule($import);
                $this->release($id);
                return $id;
            }
        }
        $this->jobs->delete($id);
        // EmDash's `createRollback` answer to a lost race.
        self::refuse('The job changed while its rollback was being created; try again', $this->jobs->find($jobId));
    }

    /**
     * Continue on a real rollback whose import doesn't name it (Ruling 34): the request that started it died before
     * the mark, so Continue marks the import under the version check and pauses its schedule, as `start()` would have.
     * Any other job, or an import that can't be rolled back now (one another rollback marked included), is left as it
     * is: the rollback's step then fails `rollback_not_marked`. The tick never adopts, so `start()` can't lose a race
     * with it.
     *
     * @throws JobException `invalid_transition` when the import kept changing.
     */
    public function adopt(int $rollbackId): void
    {
        $job = $this->jobs->find($rollbackId);
        if (null === $job || 'rollback' !== $job['kind'] || $job['dryRun']) {
            return;
        }
        if (! in_array($job['status'], ['paused', 'failed'], true)) {
            // Not one Continue resumes.
            return;
        }
        $importId = (int) $job['sourceRef'];
        for ($attempt = 0; $attempt < self::MARK_ATTEMPTS; ++$attempt) {
            $import = $this->jobs->find($importId);
            if (null === $import || null !== self::refusal($import)) {
                return;
            }
            $stats = ['rolledBackBy' => $rollbackId] + $import['stats'];
            if ($this->jobs->writeAt($importId, (int) $import['version'], ['stats' => $stats])) {
                $this->pauseSchedule($import);
                return;
            }
        }
        self::refuse('The import kept changing while this rollback took it over; try again', $job);
    }

    /**
     * Why the import can't be rolled back, or null when it can (spec R10).
     *
     * @param array<string, mixed> $job A job row.
     */
    public static function refusal(array $job): ?string
    {
        if ($job['dryRun']) {
            return 'A dry run wrote nothing to roll back';
        }
        if ('import' !== $job['kind']) {
            return 'A rollback can\'t be rolled back';
        }
        if (true !== ($job['stats']['journal'] ?? false)) {
            return 'The import ran before Flux Importer kept a journal, so it can\'t be rolled back';
        }
        if (isset($job['stats']['rolledBackBy'])) {
            return 'The import was already rolled back';
        }
        if (true === ($job['stats']['purging'] ?? false)) {
            return 'The import is past the retention period and being deleted';
        }
        if (in_array($job['status'], JobRepository::UNFINISHED, true)) {
            return 'The import hasn\'t finished; cancel it first';
        }
        if (null !== $job['leaseHolder'] && (int) $job['leaseExpires'] >= time()) {
            return 'A step of the import is still running; try again in a moment';
        }

        return null;
    }

    /**
     * Lets the marked rollback run: `paused` → `created`, tried twice, and a tick asked for, which carries it on in the
     * background when no window steps it (Ruling 31).
     *
     * @throws JobException `rollback_not_started` when the status can't be saved: the rollback waits for Continue.
     */
    private function release(int $id): void
    {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            if ($this->jobs->update($id, ['status' => 'created'], null, ['paused'])) {
                wp_schedule_single_event(time(), Scheduler::HOOK, ['rollback']);
                return;
            }
            if ('paused' !== ($this->jobs->find($id)['status'] ?? null)) {
                // Continue took it up already.
                return;
            }
        }
        throw new JobException(
            'rollback_not_started',
            'The rollback was saved but could not be started; continue it from Jobs',
            500,
        );
    }

    /**
     * Inserts the rollback job, dry or real.
     *
     * @throws JobException When the import can't be rolled back.
     */
    private function create(int $jobId, bool $dryRun, string $origin = 'api'): int
    {
        // What a stopped missing phase began is finished first, so the rollback undoes it (fix round 1, I2).
        $this->runner->settle($jobId);
        $import = $this->jobs->find($jobId);
        if (null === $import) {
            throw new JobException('job_not_found', 'Job not found', 404);
        }
        $refusal = self::refusal($import);
        if (null !== $refusal) {
            self::refuse($refusal, $import);
        }
        $id = $this->jobs->insert([
            'kind' => 'rollback',
            'template_id' => $import['templateId'],
            'template_revision' => $import['templateRevision'],
            'template' => JsonValue::decodeTemplate((string) $import['template']),
            'origin' => in_array($origin, ['wizard', 'cli', 'api'], true) ? $origin : 'api',
            'schedule_id' => $import['scheduleId'],
            'dry_run' => $dryRun,
            'publish' => $import['publish'],
            'source_kind' => 'rollback',
            'source_ref' => (string) $jobId,
            'format' => $import['format'],
            'status' => $dryRun ? 'created' : 'paused',
            'record_total' => $this->journal->count($jobId),
            'counters' => JobCounters::of([]),
            'warnings' => [],
            'stats' => ['undo' => ['deleted' => 0, 'restored' => 0, 'recovered' => 0], 'phase' => 'entities'],
            'created_by' => get_current_user_id(),
        ]);
        if (0 === $id) {
            throw new JobException('job_not_saved', 'The rollback could not be saved', 500);
        }

        return $id;
    }

    /**
     * A real rollback of a scheduled import pauses its schedule (`rolled_back`), and forgets the import as the
     * schedule's last, so its next run imports the feed again (spec R14).
     *
     * @param array<string, mixed> $import
     */
    private function pauseSchedule(array $import): void
    {
        $scheduleId = $import['scheduleId'];
        if (! is_string($scheduleId)) {
            return;
        }
        for ($attempt = 0; $attempt < self::MARK_ATTEMPTS; ++$attempt) {
            $row = $this->schedules->find($scheduleId);
            if (null === $row) {
                return;
            }
            $patch = ['enabled' => false, 'nextRunAt' => null];
            if (null === $row['pause']) {
                $patch['pause'] = [
                    'reason' => 'rolled_back',
                    'at' => Scheduler::iso(microtime(true)),
                    'jobId' => (int) $import['id'],
                ];
            }
            if ((int) ($row['lastImport']['jobId'] ?? 0) === (int) $import['id']) {
                $patch['lastImport'] = null;
            }
            if (null !== $this->schedules->write($scheduleId, (int) $row['version'], $patch)) {
                return;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null $job
     * @throws JobException Always: `invalid_transition` with the reason.
     */
    private static function refuse(string $reason, ?array $job): never
    {
        throw new JobException('invalid_transition', $reason, 409, [
            'jobStatus' => $job['status'] ?? null,
            'reason' => $reason,
        ]);
    }
}
