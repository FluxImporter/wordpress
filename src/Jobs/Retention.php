<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Notifications\NotificationRepository;

/**
 * Retention (spec R13; EmDash `purgeExpired`, `RETENTION_DAYS_DEFAULT`): finished jobs created more than `DAYS` ago go
 * with their record rows and journal rows, rollbacks first. An import a rollback still names stays until the rollback
 * goes; a job with a live lease stays; an unfinished job is never pruned. A job is marked `purging` before any of its
 * rows go, so a rollback never starts from a half-deleted journal. A run keeps to a few seconds (the tick runs it after
 * the due schedules, with the time they leave) and the next tick carries on where it stopped.
 */
final class Retention
{
    /** How long a finished job, its rows and its journal are kept. */
    public const DAYS = 30;

    /** At most this many jobs a run. */
    public const JOBS_PER_RUN = 20;

    /** At most this many record and journal rows a run. */
    public const ROWS_PER_RUN = 20000;

    /** At most this many seconds a run, when the caller doesn't say. */
    public const SECONDS = 5.0;

    /** Record rows deleted per query. */
    private const CHUNK = 1000;

    /** Journal rows deleted per query: each may hold a snapshot of up to 1 MiB. */
    private const JOURNAL_CHUNK = 200;

    /** @var Closure(): float */
    private Closure $clock;

    /**
     * @param (Closure(): float)|null     $clock         Unix seconds; `microtime(true)` by default.
     * @param NotificationRepository|null $notifications The emails sent about the jobs (WordPress Task 27), which go
     *                                                   with them.
     */
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly Journal $journal,
        private readonly JobRunner $runner,
        ?Closure $clock = null,
        private readonly ?NotificationRepository $notifications = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Prunes what is past retention, within this run's limits: `$seconds` (checked after each delete, so a run deletes
     * something however short), `JOBS_PER_RUN` and `ROWS_PER_RUN`. `done` is false when a limit stopped it before it
     * had looked at every job it found, so the next tick carries on.
     *
     * @return array{jobs: int, rows: int, done: bool} The jobs deleted, the rows deleted with them, and whether it
     *         caught up.
     */
    public function prune(float $seconds = self::SECONDS): array
    {
        $now = ($this->clock)();
        $deadline = $now + max(0.0, $seconds);
        $cutoff = gmdate('Y-m-d H:i:s', (int) floor($now - self::DAYS * DAY_IN_SECONDS));
        $jobs = 0;
        $rows = 0;
        foreach ($this->jobs->expired($cutoff, (int) floor($now), self::JOBS_PER_RUN) as $job) {
            $id = (int) $job['id'];
            if ('import' === $job['kind'] && $this->jobs->hasRollback($id)) {
                // Its rollback window lasts as long as the rollback is kept.
                continue;
            }
            if (true !== ($job['stats']['purging'] ?? false)) {
                $stats = ['purging' => true] + $job['stats'];
                if (! $this->jobs->writeAt($id, (int) $job['version'], ['stats' => $stats])) {
                    // Changed meanwhile (a Roll back, a Resume): the next run looks again.
                    continue;
                }
            }
            [$records, $all] = $this->drain(
                fn (int $n): int => $this->records->deleteSome($id, $n),
                self::CHUNK,
                $rows,
                $deadline,
            );
            $rows += $records;
            if ($all) {
                [$journal, $all] = $this->drain(
                    fn (int $n): int => $this->journal->deleteSome($id, $n),
                    self::JOURNAL_CHUNK,
                    $rows,
                    $deadline,
                );
                $rows += $journal;
            }
            if (! $all) {
                // A limit ran out mid-job: the next run carries on from the purging mark.
                return ['jobs' => $jobs, 'rows' => $rows, 'done' => false];
            }
            $this->runner->forget($job);
            $this->notifications?->deleteJob($id);
            $this->jobs->delete($id);
            ++$jobs;
            if ($rows >= self::ROWS_PER_RUN || $this->late($deadline)) {
                return ['jobs' => $jobs, 'rows' => $rows, 'done' => false];
            }
        }

        return ['jobs' => $jobs, 'rows' => $rows, 'done' => true];
    }

    /**
     * Deletes rows in chunks of `$chunk` while the run's row budget and time last; returns how many went and whether
     * none is left.
     *
     * @param  Closure(int): int $delete
     * @return array{0: int, 1: bool}
     */
    private function drain(Closure $delete, int $chunk, int $spent, float $deadline): array
    {
        $deleted = 0;
        while ($spent + $deleted < self::ROWS_PER_RUN) {
            $want = min($chunk, self::ROWS_PER_RUN - $spent - $deleted);
            $n = $delete($want);
            $deleted += $n;
            if ($n < $want) {
                return [$deleted, true];
            }
            if ($this->late($deadline)) {
                return [$deleted, false];
            }
        }

        return [$deleted, false];
    }

    private function late(float $deadline): bool
    {
        return ($this->clock)() >= $deadline;
    }
}
