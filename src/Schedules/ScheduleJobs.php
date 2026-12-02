<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Jobs\JobSource;

/**
 * The jobs a schedule's launch creates and runs (slice 4 spec C12; parity slice 6, spec J15): `RunnerJobs` over the
 * job runner.
 */
interface ScheduleJobs
{
    /**
     * Creates a real job of the template over the source's last fetch and returns its id. `launch` is the launch's
     * marker, which the job keeps and `active()` returns.
     *
     * @param  string                                                                    $templateId The template.
     * @param  JobSource                                                                 $source     The source.
     * @param  array{publish?: bool, force?: bool, launch?: string, scheduleId?: string} $options    The options.
     * @throws \FluxImporter\Importer\JobException When it can't be created.
     */
    public function create(string $templateId, JobSource $source, array $options): int;

    /**
     * Runs a step of the job, for at most `$seconds`, and returns its status after it (`created`, `running`,
     * `paused`, `completed`, `failed`, `cancelled`); null when the job is gone.
     */
    public function step(int $jobId, float $seconds): ?string;

    /**
     * The template's unfinished real job, if any: its id, when it was created (ISO 8601), and the launch marker it
     * was created with (null for one a schedule didn't create).
     *
     * @return array{id: int, createdAt: string, launch: ?string}|null
     */
    public function active(string $templateId): ?array;

    /**
     * What the job read: the fetched file's hash and staged id, for the schedule's `lastImport`; null when unknown.
     *
     * @return array{sha256: string, stagedId: string}|null
     */
    public function fetched(int $jobId): ?array;

    /**
     * Clears the dry runs left idle (spec J12); the tick calls it.
     */
    public function clearDryRuns(): void;

    /**
     * Prunes the jobs past retention, at most once an hour (parity slice 7, spec R13); the tick calls it.
     */
    public function prune(): void;
}
