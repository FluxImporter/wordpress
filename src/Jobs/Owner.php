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

    /**
     * A child's import link to its parent (template-format.md §13.4, parity slice 15): `<map>:<parent post ID>`, set
     * by each write of the child through its map, and cleared by any other write of the entity (another map's, a
     * record's of any template), so only the map's own children under that parent are its to remove.
     */
    public const META_PARENT = '_flux_importer_parent';

    /**
     * The prefix of a child's link lookup key, `_flux_importer_parent:<map>:<parent post ID>` (parity slice 15, review
     * I3): the link as a meta key, which `wp_postmeta`'s `meta_key` index finds, so a parent's children are found
     * without reading every link on the site. `syncLink()` keeps it equal to `META_PARENT` on every write.
     */
    public const LINK_PREFIX = '_flux_importer_parent:';

    /**
     * The written state's value for a mapping name the import hasn't written and someone may have changed (EmDash's
     * link `unconfirmed`): no fingerprint equals it, so the name reads as changed until a write or a refresh keeps its
     * fingerprint in its place.
     */
    public const UNCONFIRMED = '!unconfirmed';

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
     * any missing mark goes. A child's write sets its parent link (`$parentLink`); any other write clears one.
     *
     * @param array<string, string> $written
     */
    public static function stamp(
        string $entity,
        int $id,
        int $jobId,
        array $written,
        ?string $createdFrom = null,
        ?string $parentLink = null
    ): void {
        if (null !== $createdFrom && '' !== (string) get_metadata($entity, $id, Migrator::META_OWNER, true)) {
            update_metadata($entity, $id, self::META_SOURCE, $createdFrom);
        }
        update_metadata($entity, $id, self::META_JOB, (string) $jobId);
        update_metadata($entity, $id, self::META_WRITTEN, $written);
        if ('post' === $entity) {
            delete_post_meta($id, self::META_MISSING);
            if (null === $parentLink) {
                delete_post_meta($id, self::META_PARENT);
            } else {
                update_post_meta($id, self::META_PARENT, $parentLink);
            }
        }
    }

    /**
     * The lookup key of a link value.
     */
    public static function linkKey(string $link): string
    {
        return self::LINK_PREFIX . $link;
    }

    /**
     * Hooked on a post's meta being added, updated or deleted: a change of `META_PARENT`, by whatever wrote it (a
     * write, a rollback's restore, a deletion), sets the lookup key to match.
     */
    public static function metaChanged(mixed $metaIds, mixed $postId, mixed $metaKey): void
    {
        if (self::META_PARENT === $metaKey && is_numeric($postId)) {
            self::syncLink((int) $postId);
        }
    }

    /**
     * Makes the post's link lookup key match its `META_PARENT`: none without a link.
     */
    public static function syncLink(int $postId): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cache is cleared below
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
            $postId,
            $wpdb->esc_like(self::LINK_PREFIX) . '%',
        ));
        wp_cache_delete($postId, 'post_meta');
        $link = (string) get_post_meta($postId, self::META_PARENT, true);
        if ('' !== $link) {
            add_post_meta($postId, self::linkKey($link), '1');
        }
    }

    /**
     * A child's parent link value: the map and the parent post.
     */
    public static function parentLink(string $map, int $parentId): string
    {
        return $map . ':' . $parentId;
    }

    /**
     * The parent post a child's link names under the map, or null when it names none or another map.
     */
    public static function linkedParent(int $id, string $map): ?int
    {
        $link = (string) get_post_meta($id, self::META_PARENT, true);
        if (! str_starts_with($link, $map . ':')) {
            return null;
        }
        $parent = (int) substr($link, strlen($map) + 1);

        return $parent > 0 ? $parent : null;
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
