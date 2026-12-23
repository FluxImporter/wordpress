<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Throwable;

/**
 * The hooks other plugins build on (spec J13, `docs/hooks.md`). Names and argument shapes are stable from 1.0.0: a
 * context key may be added, none removed. Dry runs fire nothing. Delivery is at least once: a step killed after a
 * record's hook fires it again for that record when the job resumes, so listeners must be idempotent. A listener that
 * throws never stops the import: the record gets the warning `hook_failed`, and the write stands.
 *
 * @phpstan-type Context array{
 *     entity: string,
 *     action: string,
 *     job_id: int,
 *     template_id: string,
 *     schedule_id: ?string,
 *     owner: string,
 *     key: ?string,
 *     changes: list<array{field: string, before: mixed, after: mixed}>,
 *     rollback_of?: int,
 *     parent_id?: int
 * }
 * @phpstan-type Summary array{
 *     status: string,
 *     counters: array<string, int>,
 *     template_id: string,
 *     schedule_id: ?string,
 *     origin: string,
 *     kind: string
 * }
 */
final class Hooks
{
    public const RECORD_WRITTEN = 'flux_importer/record_written';
    public const RECORD_REMOVED = 'flux_importer/record_removed';
    public const JOB_FINISHED = 'flux_importer/job_finished';

    /**
     * After a create (`action` `create`) or update (`update`), once the entity, its meta, terms and fingerprints are
     * written, or after a rollback puts an entity's values back (`restore`, with `rollback_of` the import). Returns the
     * `hook_failed` warning when a listener threw, else null.
     *
     * @param  Context $context
     * @return array{code: string, message: string}|null
     */
    public static function recordWritten(int $objectId, array $context): ?array
    {
        return self::fire(self::RECORD_WRITTEN, $objectId, $context);
    }

    /**
     * After the missing phase trashes (`trash`) or unpublishes (`unpublish`) an entity, or a rollback deletes one
     * (`delete`); the context is `recordWritten()`'s. Returns the `hook_failed` warning when a listener threw.
     *
     * @param  Context $context
     * @return array{code: string, message: string}|null
     */
    public static function recordRemoved(int $objectId, array $context): ?array
    {
        return self::fire(self::RECORD_REMOVED, $objectId, $context);
    }

    /**
     * Once each time a real job's run reaches `completed`, `failed` or `cancelled`, an import (`kind` `import`) or a
     * rollback (`rollback`). A listener that throws is logged.
     *
     * @param Summary $summary
     */
    public static function jobFinished(int $jobId, array $summary): void
    {
        $failed = self::fire(self::JOB_FINISHED, $jobId, $summary);
        if (null !== $failed) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log(sprintf('Flux Importer: job %d: %s', $jobId, $failed['message']));
        }
    }

    /**
     * @param  non-empty-string     $hook
     * @param  array<string, mixed> $context
     * @return array{code: string, message: string}|null
     */
    private static function fire(string $hook, int $id, array $context): ?array
    {
        try {
            do_action($hook, $id, $context);
        } catch (Throwable $e) {
            return [
                'code' => 'hook_failed',
                'message' => sprintf('A listener of %s failed: %s', $hook, $e->getMessage()),
            ];
        }

        return null;
    }
}
