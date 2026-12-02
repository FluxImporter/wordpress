<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Retention;

/**
 * The job runner as a schedule drives it (spec J15): `create()` with `origin` `schedule`, then a step within the
 * seconds the tick has left; and the tick's background work: unfinished real rollbacks stepped on (WordPress Ruling 31,
 * as EmDash's pump) and retention.
 */
final class RunnerJobs implements ScheduleJobs
{
    /** The transient that spaces retention runs an hour apart once a run has caught up. */
    public const PRUNED_TRANSIENT = 'flux_importer_retention_ran';

    /** At most this many unfinished rollbacks a tick steps. */
    private const ROLLBACKS_PER_TICK = 5;

    /** A rollback isn't stepped with less time than this. */
    private const MIN_ROLLBACK_SECONDS = 1.0;

    public function __construct(
        private readonly JobRunner $runner,
        private readonly JobRepository $jobs,
        private readonly Retention $retention
    ) {
    }

    public function create(string $templateId, JobSource $source, array $options): int
    {
        return $this->runner->create($templateId, $source, ['origin' => 'schedule', 'dryRun' => false] + $options);
    }

    public function step(int $jobId, float $seconds): ?string
    {
        try {
            return $this->runner->step($jobId, $seconds)->status;
        } catch (JobException $e) {
            if ('job_not_found' === $e->errorCode) {
                return null;
            }
            throw $e;
        }
    }

    public function active(string $templateId): ?array
    {
        return $this->runner->active($templateId);
    }

    public function fetched(int $jobId): ?array
    {
        $job = $this->jobs->find($jobId);
        if (null === $job) {
            return null;
        }
        $stagedId = $job['stats']['fetched'] ?? $job['stagedId'] ?? null;
        if (! is_string($job['sha256']) || ! is_string($stagedId)) {
            return null;
        }

        return ['sha256' => $job['sha256'], 'stagedId' => $stagedId];
    }

    public function verdict(int $jobId): ?string
    {
        $job = $this->jobs->find($jobId);
        if (null === $job || 'completed' !== $job['status']) {
            return null;
        }
        $missing = $job['stats']['missing'] ?? null;
        // The first pass read no record: the runner skipped the missing phase (EmDash Fact E2).
        $read = is_array($missing) && isset($missing['fromSeq'])
            ? (int) $missing['fromSeq']
            : (int) ($job['cursor']['seq'] ?? 0);
        if (0 === $read) {
            return 'empty_feed';
        }

        return is_array($missing) && 'refused' === ($missing['verdict'] ?? null) ? 'missing_refused' : null;
    }

    public function clearDryRuns(): void
    {
        $this->runner->clearDryRuns();
    }

    public function prune(float $seconds): void
    {
        if (false !== get_transient(self::PRUNED_TRANSIENT)) {
            return;
        }
        // Set first: a request that dies mid-run waits the hour, as before.
        set_transient(self::PRUNED_TRANSIENT, 1, HOUR_IN_SECONDS);
        if (! $this->retention->prune($seconds)['done']) {
            // Stopped at its time or row limit: the next tick carries on.
            delete_transient(self::PRUNED_TRANSIENT);
        }
    }

    public function waiting(): array
    {
        return [
            'rollbacks' => [] !== $this->jobs->unfinishedRollbacks(1),
            'retention' => false === get_transient(self::PRUNED_TRANSIENT),
        ];
    }

    public function stepRollbacks(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        $more = false;
        foreach ($this->jobs->unfinishedRollbacks(self::ROLLBACKS_PER_TICK) as $job) {
            $left = $deadline - microtime(true);
            if ($left < self::MIN_ROLLBACK_SECONDS) {
                return true;
            }
            // As the user who started it, as a schedule's import runs as the user who armed it.
            $previous = get_current_user_id();
            wp_set_current_user((int) $job['createdBy']);
            try {
                $status = $this->step((int) $job['id'], $left);
            } finally {
                wp_set_current_user($previous);
            }
            $more = $more || in_array($status, ['created', 'running'], true);
        }

        return $more;
    }
}
