<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Storage\Database\Migrator;

/**
 * The meta an imported entity keeps about its import (EmDash's link row, `engine/owner.ts`; parity slice 8, spec M3,
 * M5, M13, M18): its owner (`Migrator::META_OWNER`, stamped only as it is created), the saved source that created it,
 * the last job that wrote it, what that write left (the written state), and the missing phase's mark.
 */
final class Owner
{
    /** The saved source a `source` job created the entity from (EmDash's `ownerSource`). */
    public const META_SOURCE = '_flux_importer_owner_source';

    /** The id of the last job that wrote the entity (EmDash's link `jobId`). */
    public const META_JOB = '_flux_importer_job';

    /**
     * What the last write left (EmDash's link `fields` and `writtenRev`): each mapping's fingerprint of the value the
     * entity held after it, and, for a post, `@status` and `@modified`.
     */
    public const META_WRITTEN = '_flux_importer_written';

    /** The missing phase's mark: `{jobId, action, at}`. */
    public const META_MISSING = '_flux_importer_missing';

    /** The written state's own entries for a post. */
    public const STATUS = '@status';
    public const MODIFIED = '@modified';

    /**
     * Removes the owner stamp of an entity a record of another owner (or of none) reached (EmDash's `foreignStamp`).
     */
    public static function drop(string $entity, int $id, ?string $owner): void
    {
        $stamp = (string) get_metadata($entity, $id, Migrator::META_OWNER, true);
        if ('' === $stamp || $stamp === $owner) {
            return;
        }
        delete_metadata($entity, $id, Migrator::META_OWNER);
        delete_metadata($entity, $id, self::META_SOURCE);
    }

    /**
     * After a write (or a refresh): the job, the written state and, for a create from a saved source, that source;
     * any missing mark goes.
     *
     * @param array<string, string> $written
     */
    public static function stamp(string $entity, int $id, int $jobId, array $written, ?string $createdFrom = null): void
    {
        if (null !== $createdFrom && '' !== (string) get_metadata($entity, $id, Migrator::META_OWNER, true)) {
            update_metadata($entity, $id, self::META_SOURCE, $createdFrom);
        }
        update_metadata($entity, $id, self::META_JOB, (string) $jobId);
        update_metadata($entity, $id, self::META_WRITTEN, $written);
        if ('post' === $entity) {
            delete_post_meta($id, self::META_MISSING);
        }
    }

    /**
     * The written state an entity keeps, or null.
     *
     * @return array<string, string>|null
     */
    public static function written(string $entity, int $id): ?array
    {
        $written = get_metadata($entity, $id, self::META_WRITTEN, true);
        if (! is_array($written)) {
            return null;
        }
        $out = [];
        foreach ($written as $name => $fp) {
            if (is_string($fp)) {
                $out[(string) $name] = $fp;
            }
        }

        return $out;
    }

    /**
     * The post's status and modified time, as the written state keeps them.
     *
     * @return array<string, string>
     */
    public static function postState(int $id): array
    {
        $post = get_post($id);

        return $post instanceof \WP_Post
            ? [self::STATUS => $post->post_status, self::MODIFIED => $post->post_modified_gmt]
            : [];
    }

    /**
     * The missing phase's mark on a post, or null.
     *
     * @return array{jobId: int, action: string, at: string}|null
     */
    public static function mark(int $id): ?array
    {
        $mark = get_post_meta($id, self::META_MISSING, true);
        if (! is_array($mark) || ! is_string($mark['action'] ?? null)) {
            return null;
        }

        return [
            'jobId' => (int) ($mark['jobId'] ?? 0),
            'action' => $mark['action'],
            'at' => (string) ($mark['at'] ?? ''),
        ];
    }

    public static function setMark(int $id, int $jobId, string $action): void
    {
        update_post_meta($id, self::META_MISSING, [
            'jobId' => $jobId,
            'action' => $action,
            'at' => gmdate('Y-m-d\TH:i:s.000\Z'),
        ]);
    }
}
