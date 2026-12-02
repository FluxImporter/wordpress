<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Template\Template;
use RuntimeException;
use WP_Error;
use WP_Post;
use WP_Term;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One journal row of a rollback (spec R6-R9, R12): whether its entity is kept, gone or reverted, and, for a real
 * rollback, the revert itself: a created entity deleted, an updated one given its values back, a removed one brought
 * back, a created attachment nothing uses deleted. A dry rollback decides the same and changes nothing.
 *
 * @phpstan-import-type Row from Journal
 * @phpstan-import-type Snapshot from EntitySnapshot
 */
final class Revert
{
    public function __construct(
        private readonly RecordWriter $writer,
        private readonly Journal $journal,
        private readonly RecordRepository $records
    ) {
    }

    /**
     * The row's outcome. `$prior` is the rollback's row for it when a killed step left it `writing`; `$mark` saves the
     * `writing` row before a real change.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job      The rollback job.
     * @param Closure(RecordRow): bool $mark
     */
    public function row(array $row, array $job, Template $t, ?RecordRow $prior, Closure $mark): RecordRow
    {
        $resuming = null !== $prior && RecordRow::WRITING === $prior->status;
        if (Journal::ATTACHMENT === $row['kind']) {
            return $this->attachment($row, $job, $t, $resuming, $mark);
        }
        $entity = $row['entity'];
        $key = $row['sourceKey'];
        $id = $row['objectId'];
        if (null === $id) {
            return $this->unconfirmed($row, $job, $t, $resuming, $mark);
        }
        $now = EntitySnapshot::read($entity, $id, $row['scope']);
        $action = match ($row['kind']) {
            Journal::CREATE => 'delete',
            Journal::REMOVE => 'recover',
            default => 'restore',
        };
        if (null === $now) {
            if ($resuming && 'delete' === $action) {
                // Deleted before the step was killed: finish it.
                $warnings = $this->removed($id, 'delete', $row, $job, $t, []);
                return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
            }
            return self::gone($key, $id, $action, 'The entity no longer exists');
        }
        if ('post' === $entity && self::lockedBy($id) > 0) {
            return new RecordRow(RecordRow::LOCKED, $key, $id, $action, [], [[
                'code' => 'locked',
                'message' => 'Another user is editing it; it is kept',
            ]]);
        }
        $prior = $row['prior'];
        $nowFp = EntitySnapshot::fingerprints($now, Journal::CREATE === $row['kind'] && 'post' === $entity);
        if (null === $row['written']) {
            // The import saved what it found and may not have written: kept unless it still holds just that.
            $changed = null === $prior ? ['core'] : EntitySnapshot::changedParts(
                EntitySnapshot::fingerprints($prior),
                $nowFp,
            );
            if ([] === $changed) {
                return self::gone($key, $id, $action, 'The import did not change it');
            }
            return self::changed($key, $id, $action, $changed);
        }
        $changed = EntitySnapshot::changedParts($row['written'], $nowFp);
        if ($resuming && null !== $prior) {
            // A restore stopped part way: the parts already put back are not a change since.
            $back = EntitySnapshot::fingerprints($prior);
            $changed = array_values(array_filter(
                $changed,
                static fn (string $part): bool => ($back[$part] ?? null) !== ($nowFp[$part] ?? null)
                    && ('recover' !== $action || ! in_array($part, ['core.post_status', 'core.post_name'], true)),
            ));
        }
        if ([] !== $changed) {
            return self::changed($key, $id, $action, $changed);
        }
        if ('delete' === $action) {
            return $this->delete($row, $job, $t, $mark);
        }
        if (null === $prior) {
            return self::changed($key, $id, $action, ['core']);
        }

        return $this->restore($row, $job, $t, $now, $prior, $action, $mark);
    }

    /**
     * A created entity: deleted, unless it is a user who authors posts.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param Closure(RecordRow): bool $mark
     */
    private function delete(array $row, array $job, Template $t, Closure $mark): RecordRow
    {
        $id = (int) $row['objectId'];
        $key = $row['sourceKey'];
        if ('user' === $row['entity'] && self::authored($id) > 0) {
            return new RecordRow(RecordRow::CONFLICT, $key, $id, 'delete', [], [[
                'code' => 'rollback_has_content',
                'message' => sprintf('The user is the author of %d posts; it is kept', self::authored($id)),
            ]]);
        }
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $id, 'delete');
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $id, 'delete'));
        self::deleteEntity($row['entity'], $id);
        $warnings = $this->removed($id, 'delete', $row, $job, $t, []);

        return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
    }

    /**
     * An updated or removed entity: its journalled values put back.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param Snapshot                 $now
     * @param Snapshot                 $prior
     * @param Closure(RecordRow): bool $mark
     */
    private function restore(
        array $row,
        array $job,
        Template $t,
        array $now,
        array $prior,
        string $action,
        Closure $mark
    ): RecordRow {
        $id = (int) $row['objectId'];
        $key = $row['sourceKey'];
        $entity = $row['entity'];
        $changes = EntitySnapshot::changes($now, $prior);
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $id, $action, $changes);
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $id, $action, $changes));
        if ('recover' === $action && 'trash' === get_post_status($id)) {
            wp_untrash_post($id);
            $now = EntitySnapshot::read($entity, $id, $row['scope']) ?? $now;
        }
        $warnings = EntitySnapshot::restore($entity, $id, $now, $prior);
        if ('post' === $entity) {
            $after = EntitySnapshot::read($entity, $id, $row['scope']);
            if (null !== $after) {
                $this->journal->handOver($entity, $id, (int) $row['jobId'], EntitySnapshot::fingerprints($after, true));
            }
        }
        $failed = Hooks::recordWritten($id, self::context($row, $job, $t, 'restore', $changes));
        if (null !== $failed) {
            $warnings[] = $failed;
        }

        return new RecordRow(RecordRow::REVERTED, $key, $id, $action, $changes, [], $warnings);
    }

    /**
     * A create whose id the journal never got (the import stopped between the write and `wrote()`): a post found by its
     * key is moved to Trash, since the import can't show it made it; a user or term is kept.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param  Closure(RecordRow): bool $mark
     * @throws RuntimeException When WordPress doesn't move the post to the Trash.
     */
    private function unconfirmed(array $row, array $job, Template $t, bool $resuming, Closure $mark): RecordRow
    {
        $key = $row['sourceKey'];
        $found = null === $key ? null : $this->writer->find($t, $key);
        if (null === $found) {
            return self::gone($key, null, 'delete', 'The import did not create it');
        }
        if ('post' !== $row['entity']) {
            return self::changed($key, $found, 'delete', ['core']);
        }
        $trashed = 'trash' === get_post_status($found);
        if ($trashed && ! $resuming) {
            return self::gone($key, $found, 'delete', 'It is in the Trash already');
        }
        $warning = [
            'code' => 'rollback_trashed',
            'message' => 'The import may not have finished creating it, so it was moved to the Trash, not deleted',
        ];
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $found, 'delete', [], [], [$warning]);
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $found, 'delete'));
        if (! $trashed && ! wp_trash_post($found) instanceof WP_Post) {
            throw new RuntimeException('post: it could not be moved to the Trash');
        }
        $warnings = $this->removed($found, 'trash', $row, $job, $t, [$warning]);

        return new RecordRow(RecordRow::REVERTED, $key, $found, 'delete', [], [], $warnings);
    }

    /**
     * A created attachment (spec R8): deleted when nothing but the entities this rollback deletes uses it.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param  Closure(RecordRow): bool $mark
     * @throws RuntimeException When WordPress doesn't delete the attachment.
     */
    private function attachment(array $row, array $job, Template $t, bool $resuming, Closure $mark): RecordRow
    {
        $id = (int) $row['objectId'];
        $key = (string) $id;
        if (! get_post($id) instanceof WP_Post) {
            if ($resuming) {
                $warnings = $this->removed($id, 'delete', $row, $job, $t, []);
                return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
            }
            return self::gone($key, $id, 'delete', 'The attachment no longer exists');
        }
        $users = $this->usedBy($id, $this->records->entityIds((int) $job['id'], 'delete'));
        if ([] !== $users) {
            return new RecordRow(RecordRow::CONFLICT, $key, $id, 'delete', [], [[
                'code' => 'attachment_in_use',
                'message' => sprintf('Posts %s use it; it is kept', implode(', ', $users)),
            ]]);
        }
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $id, 'delete');
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $id, 'delete'));
        if (! wp_delete_attachment($id, true) instanceof WP_Post) {
            throw new RuntimeException('attachment: it could not be deleted');
        }
        $warnings = $this->removed($id, 'delete', $row, $job, $t, []);

        return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
    }

    /**
     * Fires `record_removed` and returns the warnings with `hook_failed` added when a listener threw.
     *
     * @param  Row                                                        $row
     * @param  array<string, mixed>                                       $job
     * @param  list<array{field?: string, code: string, message: string}> $warnings
     * @return list<array{field?: string, code: string, message: string}>
     */
    private function removed(int $id, string $action, array $row, array $job, Template $t, array $warnings): array
    {
        $failed = Hooks::recordRemoved($id, self::context($row, $job, $t, $action, []));
        if (null !== $failed) {
            $warnings[] = $failed;
        }

        return $warnings;
    }

    /**
     * The posts, other than `$except`, whose featured image is the attachment or whose content shows it.
     *
     * @param  list<int> $except
     * @return list<int>
     */
    private function usedBy(int $attachmentId, array $except): array
    {
        global $wpdb;
        $file = (string) get_post_meta($attachmentId, '_wp_attached_file', true);
        $like = '%' . $wpdb->esc_like('wp-image-' . $attachmentId) . '%';
        $fileLike = '' === $file ? $like : '%' . $wpdb->esc_like($file) . '%';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s"
            . " UNION SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment')"
            . ' AND (post_content LIKE %s OR post_content LIKE %s)',
            (string) $attachmentId,
            $like,
            $fileLike,
        ));
        $ids = array_map('intval', is_array($ids) ? $ids : []);

        return array_values(array_diff($ids, $except, [$attachmentId]));
    }

    /**
     * @param  Row                                                     $row
     * @param  array<string, mixed>                                    $job
     * @param  list<array{field: string, before: mixed, after: mixed}> $changes
     * @return array{entity: string, action: string, job_id: int, template_id: string, schedule_id: ?string,
     *     owner: string, key: ?string, changes: list<array{field: string, before: mixed, after: mixed}>,
     *     rollback_of: int}
     */
    private static function context(array $row, array $job, Template $t, string $action, array $changes): array
    {
        return [
            'entity' => $row['entity'],
            'action' => $action,
            'job_id' => (int) $job['id'],
            'template_id' => (string) $job['templateId'],
            'schedule_id' => is_string($job['scheduleId'] ?? null) ? $job['scheduleId'] : null,
            'owner' => (string) ($t->owner() ?? ''),
            'key' => $row['sourceKey'],
            'changes' => $changes,
            'rollback_of' => (int) $row['jobId'],
        ];
    }

    /**
     * @throws RuntimeException When WordPress doesn't delete it.
     */
    private static function deleteEntity(string $entity, int $id): void
    {
        if ('user' === $entity) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            if (! wp_delete_user($id)) {
                throw new RuntimeException('user: it could not be deleted');
            }
            return;
        }
        if ('term' === $entity) {
            $term = get_term($id);
            $deleted = $term instanceof WP_Term ? wp_delete_term($id, $term->taxonomy) : false;
            if (true !== $deleted) {
                $why = $deleted instanceof WP_Error ? ': ' . $deleted->get_error_message() : '';
                throw new RuntimeException('term: it could not be deleted' . $why);
            }
            return;
        }
        if (! wp_delete_post($id, true) instanceof WP_Post) {
            throw new RuntimeException('post: it could not be deleted');
        }
    }

    /**
     * The user who holds the post's edit lock, other than the current one; 0 when none does.
     */
    private static function lockedBy(int $id): int
    {
        require_once ABSPATH . 'wp-admin/includes/post.php';
        $user = wp_check_post_lock($id);

        return false === $user ? 0 : (int) $user;
    }

    /**
     * How many posts of any type the user authors.
     */
    private static function authored(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author = %d AND post_type NOT IN ('revision')",
            $userId,
        ));
    }

    private static function gone(?string $key, ?int $id, string $action, string $why): RecordRow
    {
        return new RecordRow(RecordRow::UNCHANGED, $key, $id, $action, [], [], [[
            'code' => 'nothing_to_roll_back',
            'message' => $why . '; there is nothing to roll back',
        ]]);
    }

    /**
     * @param list<string> $parts
     */
    private static function changed(?string $key, ?int $id, string $action, array $parts): RecordRow
    {
        return new RecordRow(RecordRow::CONFLICT, $key, $id, $action, [], [[
            'code' => 'rollback_changed',
            'message' => sprintf(
                'It changed since the import wrote it (%s); it is kept',
                implode(', ', array_map(static fn (string $p): string => str_replace('core.', '', $p), $parts)),
            ),
        ]]);
    }
}
