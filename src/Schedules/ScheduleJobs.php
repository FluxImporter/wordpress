<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * The jobs a schedule's launch creates and runs (spec C12). Slice 1's job path until Task 9 replaces it.
 */
interface ScheduleJobs
{
    /**
     * Creates a job of the template over the file at `$path` and returns its id. `launch` is the schedule launch's
     * marker, which the job keeps and `active()` returns.
     *
     * @param  string                                                     $templateId The template to run.
     * @param  string                                                     $path       The staged file.
     * @param  array{publish?: bool, delimiter?: string, launch?: string} $options    The job's options.
     * @throws \FluxImporter\Importer\JobException When it can't be created.
     */
    public function create(string $templateId, string $path, array $options): int;

    /**
     * Runs the job's next chunk, for at most `$seconds`, and returns its status after it (`running`, `paused`,
     * `completed`, `failed`, `cancelled`); null when the job is gone.
     */
    public function step(int $jobId, float $seconds): ?string;

    /**
     * The template's unfinished job (pending, running or paused), if any: its id, when it was created (ISO 8601),
     * and the launch marker it was created with (null for one a schedule didn't create).
     *
     * @return array{id: int, createdAt: string, launch: ?string}|null
     */
    public function active(string $templateId): ?array;
}
