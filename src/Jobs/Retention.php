<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;

/**
 * Retention (spec R13; EmDash `purgeExpired`, `RETENTION_DAYS_DEFAULT`): finished jobs created more than `DAYS` ago go
 * with their record rows and journal rows, rollbacks first. An import a rollback still names stays until the rollback
 * goes; a job with a live lease stays; an unfinished job is never pruned. A job is marked `purging` before any of its
 * rows go, so a rollback never starts from a half-deleted journal.
 */
final class Retention
{
    /** How long a finished job, its rows and its journal are kept. */
    public const DAYS = 30;

    /** At most this many jobs a run. */
    public const JOBS_PER_RUN = 20;

    /** At most this many record and journal rows a run. */
    public const ROWS_PER_RUN = 20000;

    /** Rows deleted per query. */
    private const CHUNK = 1000;

    /** @var Closure(): float */
    private Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Unix seconds; `microtime(true)` by default.
     */
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly Journal $journal,
        private readonly JobRunner $runner,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Prunes what is past retention, within this run's limits.
     *
     * @return array{jobs: int, rows: int} The jobs deleted, and the rows deleted with them.
     */
    public function prune(): array
    {
        $now = ($this->clock)();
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
            $rows += $this->drain(fn (int $n): int => $this->records->deleteSome($id, $n), $rows);
            $rows += $this->drain(fn (int $n): int => $this->journal->deleteSome($id, $n), $rows);
            if ($rows >= self::ROWS_PER_RUN) {
                // The budget ran out, maybe mid-job: the next run carries on from the purging mark.
                break;
            }
            $this->runner->forget($job);
            $this->jobs->delete($id);
            ++$jobs;
        }

        return ['jobs' => $jobs, 'rows' => $rows];
    }

    /**
     * Deletes rows in chunks while the run's row budget lasts; returns how many went.
     *
     * @param Closure(int): int $delete
     */
    private function drain(Closure $delete, int $spent): int
    {
        $deleted = 0;
        while ($spent + $deleted < self::ROWS_PER_RUN) {
            $n = $delete(min(self::CHUNK, self::ROWS_PER_RUN - $spent - $deleted));
            $deleted += $n;
            if ($n < self::CHUNK) {
                break;
            }
        }

        return $deleted;
    }
}
