<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Jobs\JobSource;

/**
 * The jobs a schedule's launch creates and runs (slice 4 spec C12; parity slice 6, spec J15): `RunnerJobs` over the
 * job runner.
 *
 * @phpstan-type LaunchOptions array{
 *     publish?: bool,
 *     force?: bool,
 *     launch?: string,
 *     scheduleId?: string,
 *     missing?: false|array{maxPercent: int},
 *     missingUnset?: bool,
 *     minRecords?: int
 * }
 */
interface ScheduleJobs
{
    /**
     * Creates a real job of the template over the source's last fetch and returns its id. `launch` is the launch's
     * marker, which the job keeps and `active()` returns; `missing` is the job option of the schedule's setting, and
     * `minRecords` its minimum (the job fails `TOO_FEW_RECORDS` below it).
     *
     * @param  string        $templateId The template.
     * @param  JobSource     $source     The source.
     * @param  LaunchOptions $options    The options.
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
     * Why a finished job pauses its schedule (`RunVerdict`; EmDash `runVerdict`): for a completed job, `empty_feed`
     * when its first pass read no record and `missing_refused` when its missing phase refused (parity slice 8, Ruling
     * 37); for a failed one, `too_few_records` or `empty_feed` for `TOO_FEW_RECORDS` (WordPress Task 27), else
     * `job_failed`; `cancelled` for a cancelled one. Null when it doesn't pause, or when the job is gone or unfinished.
     */
    public function verdict(int $jobId): ?string;

    /**
     * Clears the dry runs left idle (spec J12); the tick calls it.
     */
    public function clearDryRuns(): void;

    /**
     * Prunes the jobs past retention within `$seconds` (parity slice 7, spec R13): again at the next tick when it
     * stopped at its limits, else after an hour. The tick calls it with the time its due schedules left.
     */
    public function prune(float $seconds): void;

    /**
     * Steps the unfinished real rollbacks on, within `$seconds` (WordPress Ruling 31): a rollback keeps going when the
     * window that started it closes. True when one has more to do.
     */
    public function stepRollbacks(float $seconds): bool;

    /**
     * What waits for the tick's background work: an unfinished real rollback, and retention that is due. The tick
     * keeps a share of its budget for each, so busy schedules can't starve them.
     *
     * @return array{rollbacks: bool, retention: bool}
     */
    public function waiting(): array;
}
