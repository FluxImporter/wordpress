<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use FluxImporter\Jobs\MinRecords;

/**
 * A scheduled run's outcome and the pause it causes (EmDash `schedules.ts` `runVerdict`; WordPress Task 27, carried
 * from Task 26): a failure is `job_failed`, except `TOO_FEW_RECORDS`, which is `too_few_records` unless the count read
 * no record at all, which is an empty feed (as when no `minRecords` is set); a cancel is `cancelled`; a completed run
 * whose first pass read nothing is an empty feed, and one whose missing phase (or a child map's threshold) refused is
 * `missing_refused`.
 */
final class RunVerdict
{
    /**
     * Null for a job that has not ended.
     *
     * @param  array<string, mixed> $job The job, as `JobRepository` reads it.
     * @return array{outcome: string, pause: ?string}|null
     */
    public static function of(array $job): ?array
    {
        $status = $job['status'] ?? null;
        if ('failed' === $status) {
            if (MinRecords::CODE !== ($job['error']['code'] ?? null)) {
                return ['outcome' => 'failed', 'pause' => 'job_failed'];
            }
            $counted = $job['stats']['counted']['seq'] ?? null;
            $read = is_int($counted) ? $counted : (int) ($job['cursor']['seq'] ?? 0);

            return $read > 0
                ? ['outcome' => 'too_few_records', 'pause' => 'too_few_records']
                : ['outcome' => 'empty_feed', 'pause' => 'empty_feed'];
        }
        if ('cancelled' === $status) {
            return ['outcome' => 'cancelled', 'pause' => 'cancelled'];
        }
        if ('completed' !== $status) {
            return null;
        }
        $missing = $job['stats']['missing'] ?? null;
        // The first pass read no record: the runner skipped the missing phase (EmDash Fact E2).
        $read = is_array($missing) && isset($missing['fromSeq'])
            ? (int) $missing['fromSeq']
            : (int) ($job['cursor']['seq'] ?? 0);
        if (0 === $read) {
            return ['outcome' => 'empty_feed', 'pause' => 'empty_feed'];
        }
        if (is_array($missing) && 'refused' === ($missing['verdict'] ?? null)) {
            return ['outcome' => 'missing_refused', 'pause' => 'missing_refused'];
        }
        // Parity slice 15 (template-format.md §13.4 "The threshold"): a child map's refusal pauses as the phase's does.
        if ([] !== (array) ($job['stats']['childMissing']['refused'] ?? [])) {
            return ['outcome' => 'missing_refused', 'pause' => 'missing_refused'];
        }

        return ['outcome' => 'completed', 'pause' => null];
    }
}
