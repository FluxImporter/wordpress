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
 * seconds the tick has left.
 */
final class RunnerJobs implements ScheduleJobs
{
    /** The transient that spaces retention runs an hour apart. */
    public const PRUNED_TRANSIENT = 'flux_importer_retention_ran';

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

    public function clearDryRuns(): void
    {
        $this->runner->clearDryRuns();
    }

    public function prune(): void
    {
        if (false !== get_transient(self::PRUNED_TRANSIENT)) {
            return;
        }
        set_transient(self::PRUNED_TRANSIENT, 1, HOUR_IN_SECONDS);
        $this->retention->prune();
    }
}
