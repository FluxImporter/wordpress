<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;

/**
 * Slice 1's jobs as a schedule runs them (spec C12): `JobRunner::create()`, then one `run()` a step within the
 * seconds the tick has left.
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

    public function step(int $jobId, float $seconds): ?string
    {
        try {
            $job = $this->jobs->run($jobId, $seconds);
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

    public function active(string $templateId): ?array
    {
        $job = $this->jobs->active($templateId);
        $at = null === $job ? false : strtotime((string) $job['createdAt'] . ' UTC');

        return null === $job ? null : [
            'id'        => (int) $job['id'],
            'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z', false === $at ? 0 : $at),
            'launch'    => is_string($job['stats']['launch'] ?? null) ? $job['stats']['launch'] : null,
        ];
    }
}
