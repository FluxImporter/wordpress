<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;

/**
 * Slice 1's jobs as a schedule runs them (spec C12): `JobRunner::create()`, then one `run()` a step.
 */
final class SliceOneJobs implements ScheduleJobs
{
    public function __construct(private readonly JobRunner $jobs)
    {
    }

    public function create(string $templateId, string $path, array $options): int
    {
        return (int) $this->jobs->create($templateId, $path, $options)['id'];
    }

    public function step(int $jobId): ?string
    {
        try {
            $job = $this->jobs->run($jobId);
        } catch (JobException $e) {
            if ('job_not_found' === $e->errorCode) {
                return null;
            }
            // The runner marked a job that raised failed; one that had already ended keeps its status.
            $job = $this->jobs->get($jobId);
            if (null === $job) {
                return null;
            }
            $status = (string) $job['status'];
            return in_array($status, ['completed', 'failed', 'cancelled'], true) ? $status : 'failed';
        }

        return (string) $job['status'];
    }
}
