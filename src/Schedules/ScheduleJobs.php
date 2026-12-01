<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * The jobs a schedule's launch creates and runs (spec C12). Slice 1's job path until Task 9 replaces it.
 */
interface ScheduleJobs
{
    /**
     * Creates a job of the template over the file at `$path` and returns its id.
     *
     * @param  string                                    $templateId The template to run.
     * @param  string                                    $path       The staged file.
     * @param  array{publish?: bool, delimiter?: string} $options
     * @throws \FluxImporter\Importer\JobException When it can't be created.
     */
    public function create(string $templateId, string $path, array $options): int;

    /**
     * Runs the job's next chunk and returns its status after it (`running`, `paused`, `completed`, `failed`,
     * `cancelled`); null when the job is gone.
     */
    public function step(int $jobId): ?string;
}
