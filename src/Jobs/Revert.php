<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\StepBudget;
use FluxImporter\Importer\UserPermissions;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\Template;
use RuntimeException;
use WP_Error;
use WP_Post;
use WP_Term;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One journal row of a rollback (spec R6-R9, R12; WordPress Ruling 30): whether its entity is kept, gone or reverted,
 * and, for a real rollback, the revert itself: a created post moved to the Trash and a created user or term deleted, an
 * updated one given its values back, a removed one brought back, a created attachment nothing uses deleted. Only what
 * the journal proves the import created goes, and never what others have built on since. A dry rollback decides the
 * same and changes nothing.
 *
 * @phpstan-import-type Row from Journal
 * @phpstan-import-type Snapshot from EntitySnapshot
 */
final class Revert
{
    /**
     * The user meta that says an imported user has signed in (WordPress Ruling 30): `session_tokens` goes with the
     * last session, at sign-out or a password reset, so the rollback keeps its own lasting trace.
     */
    public const SIGNED_IN = '_flux_importer_signed_in';

    /**
     * `record_removed`'s action for a created user a network site's rollback took off that site (Ruling 49).
     */
    public const REMOVE_FROM_SITE = 'remove_from_site';

    public function __construct(
        private readonly RecordWriter $writer,
        private readonly Journal $journal,
        private readonly RecordRepository $records
    ) {
    }

    /**
     * Notes that a user an import created has signed in, or set a password: `wp_login` and `after_password_reset`.
     * One meta write, the first time only, and only for imported users.
     */
    public static function signedIn(mixed $user): void
    {
        if (! $user instanceof \WP_User || '' === (string) get_user_meta($user->ID, Migrator::META_KEY, true)) {
            return;
        }
        if ('' === (string) get_user_meta($user->ID, self::SIGNED_IN, true)) {
            update_user_meta($user->ID, self::SIGNED_IN, '1');
        }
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
        $out = $this->outcome($row, $job, $t, $prior, $mark);
        $orphaned = $this->parentRemoved($row, $out);
        if (null !== $orphaned) {
            $out->warnings[] = $orphaned;
        }

        return $out;
    }

    /**
     * A child the rollback leaves as it is, whose parent the import created (template-format.md §13.5, review I2):
     * it keeps its link to that parent, which the rollback reaches after it (newest first) and removes unless the
     * parent changed since, so the warning says so (EmDash's `rollback_parent_removed`).
     *
     * @param  Row $row
     * @return array{code: string, message: string}|null
     */
    private function parentRemoved(array $row, RecordRow $out): ?array
    {
        if (null === $row['childMap'] || null === $row['parentKey']) {
            return null;
        }
        if (in_array($out->status, [RecordRow::REVERTED, RecordRow::WRITING], true)) {
            return null;
        }
        if (RecordRow::PLANNED === $out->status && in_array($out->action, ['delete', 'restore', 'recover'], true)) {
            return null;
        }
        if (! $this->journal->created($row['jobId'], 'post', $row['parentKey'])) {
            return null;
        }

        return [
            'code' => 'rollback_parent_removed',
            'message' => sprintf(
                'Kept its link to its parent %s, which this rollback removes unless the parent changed since',
                $row['parentKey'],
            ),
        ];
    }

    /**
     * @param Row                      $row
     * @param array<string, mixed>     $job      The rollback job.
     * @param Closure(RecordRow): bool $mark
     */
    private function outcome(array $row, array $job, Template $t, ?RecordRow $prior, Closure $mark): RecordRow
    {
        $resuming = null !== $prior && RecordRow::WRITING === $prior->status;
        $finishing = $resuming && 'delete' === $prior->action;
        if (Journal::ATTACHMENT === $row['kind']) {
            return $this->attachment($row, $job, $t, $resuming, $mark);
        }
        $entity = $row['entity'];
        $key = $row['sourceKey'];
        $id = $row['objectId'];
        if (null === $id) {
            return $this->unconfirmed($row, $job, $t, $resuming ? $prior->entityId : null, $mark);
        }
        $now = EntitySnapshot::read($entity, $id, $row['scope']);
        $action = match ($row['kind']) {
            Journal::CREATE => 'delete',
            Journal::REMOVE => 'recover',
            default => 'restore',
        };
        if (null === $now) {
            if ($finishing && 'delete' === $action) {
                // Deleted before the step was killed: finish it.
                $warnings = $this->removed($id, 'delete', $row, $job, $t, []);
                return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
            }
            return self::gone($key, $id, $action, 'The entity no longer exists');
        }
        if ('delete' === $action && 'post' === $entity && 'trash' === get_post_status($id)) {
            if ($finishing) {
                // Moved to the Trash before the step was killed: finish it.
                $warnings = $this->removed($id, 'trash', $row, $job, $t, []);
                return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
            }
            return self::gone($key, $id, $action, 'It is in the Trash already');
        }
        if ($finishing && 'delete' === $action && ! $job['dryRun']) {
            // A delete the killed step began: what it changed is no edit since (spec R9).
            return $this->delete($row, $job, $t, $mark);
        }
        if ('post' === $entity && EditLock::holder($id) > 0) {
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
     * A created entity (Ruling 30): a post moved to the Trash, a user or term deleted, unless others have built on it
     * since (`rollback_has_content`), which keeps it.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param Closure(RecordRow): bool $mark
     */
    private function delete(array $row, array $job, Template $t, Closure $mark): RecordRow
    {
        $id = (int) $row['objectId'];
        $key = $row['sourceKey'];
        $entity = $row['entity'];
        $builtOn = $this->builtOn($entity, $id, (int) $row['jobId'], (int) $job['id']);
        if (null !== $builtOn) {
            return new RecordRow(RecordRow::CONFLICT, $key, $id, 'delete', [], [[
                'code' => 'rollback_has_content',
                'message' => $builtOn . '; it is kept',
            ]]);
        }
        $denied = 'user' === $entity ? UserPermissions::rollbackProblem($id, true) : null;
        if (null !== $denied) {
            return new RecordRow(RecordRow::FAILED, $key, $id, 'delete', [], [$denied]);
        }
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $id, 'delete');
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $id, 'delete'));
        $done = self::deleteEntity($entity, $id);
        $warnings = self::REMOVE_FROM_SITE === $done ? [[
            'code' => 'removed_from_site',
            'message' => 'The user was removed from this site; their account stays on the network',
        ]] : [];
        $warnings = $this->removed($id, $done, $row, $job, $t, $warnings);

        return new RecordRow(RecordRow::REVERTED, $key, $id, 'delete', [], [], $warnings);
    }

    /**
     * What others have built on the created entity since (Ruling 30), or null: a post's comments, menu items or child
     * posts; a user's posts, comments or sign-ins; a term's objects. The attachments the import itself stored for the
     * post (parity slice 9, spec I17) are not built on it: the media phase deletes them when nothing else uses them.
     * Nor are the child posts this rollback has removed or plans to remove before reaching their parent (parity slice
     * 15, review I1: children linked through `post_parent`, undone first, wait in the Trash).
     */
    private function builtOn(string $entity, int $id, int $importId, int $rollbackId): ?string
    {
        global $wpdb;
        if ('user' === $entity) {
            if (self::authored($id) > 0) {
                return sprintf('The user is the author of %d posts', self::authored($id));
            }
            $comments = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->comments} WHERE user_id = %d",
                $id,
            ));
            if ($comments > 0) {
                return sprintf('The user wrote %d comments', $comments);
            }
            $sessions = get_user_meta($id, 'session_tokens', true);
            $signedIn = '' !== (string) get_user_meta($id, self::SIGNED_IN, true)
                || (is_array($sessions) && [] !== $sessions);
            return $signedIn ? 'The user has signed in' : null;
        }
        if ('term' === $entity) {
            $term = get_term($id);
            $count = $term instanceof WP_Term ? (int) $term->count : 0;
            return $count > 0 ? sprintf('%d entries are filed under the term', $count) : null;
        }
        $post = get_post($id);
        if ($post instanceof WP_Post && (int) $post->comment_count > 0) {
            return sprintf('The post has %d comments', (int) $post->comment_count);
        }
        $menus = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} t ON t.post_id = m.post_id"
            . " AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type'"
            . " WHERE m.meta_key = '_menu_item_object_id' AND m.meta_value = %s",
            (string) $id,
        ));
        if ($menus > 0) {
            return 'A menu links to the post';
        }
        $children = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type NOT IN ('revision')",
            $id,
        ));
        $children = array_values(array_map('intval', is_array($children) ? $children : []));
        $children = array_values(array_diff($children, $this->journal->attachments($importId, $children)));
        $children = count(array_diff($children, $this->records->removedBy($rollbackId, $children)));

        return $children > 0 ? sprintf('The post has %d child entries', $children) : null;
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
        $changes = EntitySnapshot::changes($now, $prior, 'post' === $entity && null !== $t->publishedAt());
        $roles = is_array($prior['core']['roles'] ?? null)
            ? array_values(array_map('strval', $prior['core']['roles']))
            : null;
        $denied = 'user' === $entity ? UserPermissions::rollbackProblem($id, false, $roles) : null;
        if (null !== $denied) {
            return new RecordRow(RecordRow::FAILED, $key, $id, $action, $changes, [$denied]);
        }
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $id, $action, $changes);
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $id, $action, $changes));
        if ('recover' === $action && 'trash' === get_post_status($id)) {
            wp_untrash_post($id);
            $now = EntitySnapshot::read($entity, $id, $row['scope']) ?? $now;
        }
        $warnings = EntitySnapshot::restore($entity, $id, $now, $prior);
        $unjournaled = $row['scope']['unjournaled'] ?? [];
        if ([] !== $unjournaled) {
            $warnings[] = [
                'code' => 'rollback_partial',
                'message' => sprintf(
                    'Not put back: %s, whose destination doesn\'t say where it stores them; they are as the import '
                    . 'wrote them',
                    implode(', ', $unjournaled),
                ),
            ];
        }
        if ('post' === $entity) {
            $this->journal->handOver($entity, $id, (int) $row['jobId']);
        }
        $failed = Hooks::recordWritten($id, self::context($row, $job, $t, 'restore', $changes));
        if (null !== $failed) {
            $warnings[] = $failed;
        }

        return new RecordRow(RecordRow::REVERTED, $key, $id, $action, $changes, [], $warnings);
    }

    /**
     * A create whose id the journal never got (Ruling 30). A write that failed, or that no step was in, made nothing:
     * gone. One a killed step cut off (its record row still `writing`) may have made the post found by its key, which
     * is moved to the Trash only when nothing says otherwise: saved within the step that began the write, and written
     * by no other import since (EmDash's created-after-and-untouched test). A user or term, or any other post, is kept.
     * `$resumed` is the post a killed step of this rollback was moving to the Trash.
     *
     * @param Row                      $row
     * @param array<string, mixed>     $job
     * @param  Closure(RecordRow): bool $mark
     * @throws RuntimeException When WordPress doesn't move the post to the Trash.
     */
    private function unconfirmed(array $row, array $job, Template $t, ?int $resumed, Closure $mark): RecordRow
    {
        $key = $row['sourceKey'];
        $warning = self::unconfirmedWarning('trash');
        $left = null === $resumed ? null : get_post_status($resumed);
        if (null !== $resumed && ('trash' === $left || false === $left)) {
            // Moved to the Trash, or deleted with the Trash turned off, before the step was killed: finish it.
            $action = false === $left ? 'delete' : 'trash';
            $warnings = $this->removed($resumed, $action, $row, $job, $t, [self::unconfirmedWarning($action)]);
            return new RecordRow(RecordRow::REVERTED, $key, $resumed, 'delete', [], [], $warnings);
        }
        $write = $this->records->find($row['jobId'], $row['seq']);
        if (null === $key || null === $write || RecordRow::WRITING !== $write->status) {
            return self::gone($key, null, 'delete', 'The import did not create it');
        }
        $found = $this->writer->find($t, $key);
        if (null === $found) {
            return self::gone($key, null, 'delete', 'The import did not create it');
        }
        if ('post' !== $row['entity'] || ! $this->madeBy($row, $found)) {
            return new RecordRow(RecordRow::CONFLICT, $key, $found, 'delete', [], [[
                'code' => 'rollback_unconfirmed',
                'message' => 'The journal can\'t show the import created it; it is kept',
            ]]);
        }
        $builtOn = $this->builtOn('post', $found, (int) $row['jobId'], (int) $job['id']);
        if (null !== $builtOn) {
            return new RecordRow(RecordRow::CONFLICT, $key, $found, 'delete', [], [[
                'code' => 'rollback_has_content',
                'message' => $builtOn . '; it is kept',
            ]]);
        }
        if ($job['dryRun']) {
            return new RecordRow(RecordRow::PLANNED, $key, $found, 'delete', [], [], [$warning]);
        }
        $mark(new RecordRow(RecordRow::WRITING, $key, $found, 'delete'));
        $action = self::trash($found);
        $warnings = $this->removed($found, $action, $row, $job, $t, [self::unconfirmedWarning($action)]);

        return new RecordRow(RecordRow::REVERTED, $key, $found, 'delete', [], [], $warnings);
    }

    /**
     * Whether the post the key finds is the cut-off write's own: last saved no sooner than the write began and within
     * the step that began it (its budget and the lease's grace), and named by no other import's journal.
     *
     * @param Row $row
     */
    private function madeBy(array $row, int $postId): bool
    {
        $begun = $this->journal->begunAt($row['id']);
        $post = get_post($postId);
        if (null === $begun || ! $post instanceof WP_Post) {
            return false;
        }
        $saved = strtotime($post->post_modified_gmt . ' UTC');
        $window = (int) ceil(StepBudget::seconds()) + JobRunner::LEASE_GRACE_SECONDS;
        if (false === $saved || $saved < $begun - 1 || $saved > $begun + $window) {
            return false;
        }

        return ! $this->journal->namedByOthers('post', $postId, $row['jobId']);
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
        // The rollback's own posts: those it deletes, and those it restores, which get back what they held before
        // the import (in a dry rollback too, so its count matches the real one).
        $own = array_merge(
            $this->records->entityIds((int) $job['id'], 'delete'),
            $this->records->entityIds((int) $job['id'], 'restore'),
        );
        $import = (int) $row['jobId'];
        $users = $this->usedBy($id, $own, $t);
        // Another import reused it (Ruling 39): it is always kept.
        foreach ((array) get_post_meta($id, MediaImporter::META_USED_BY) as $user) {
            if ((int) $user !== $import) {
                $users[] = 'import ' . (int) $user;
            }
        }
        /**
         * Whatever else uses an attachment the rollback would delete: a non-empty list keeps it (fix round 1, M5).
         *
         * @param list<string> $users        What uses it, as shown ("post 12"); add a short name to keep it.
         * @param int          $attachmentId The attachment.
         * @param int          $importId     The import being rolled back.
         */
        $filtered = apply_filters('flux_importer/attachment_in_use', $users, $id, $import);
        // A listener that returns no list must not delete it: what is known to use it still counts (fix round 2, N6).
        $users = is_array($filtered) ? array_values(array_map('strval', $filtered)) : $users;
        if ([] !== $users) {
            return new RecordRow(RecordRow::CONFLICT, $key, $id, 'delete', [], [[
                'code' => 'attachment_in_use',
                'message' => sprintf('Used by %s; it is kept', implode(', ', array_slice($users, 0, 10))),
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
     * What uses the attachment, besides the rollback's own posts `$except` (parity slice 9, spec I16): another
     * post's featured image, content (`wp-image-<id>`, the file's path or a sized copy's, a block's `"id":<id>`, a
     * gallery's ids), parent, or WooCommerce gallery; the template's own media meta on another entity; a term's
     * `thumbnail_id`; the site icon, site logo or custom logo. Each as it is shown ("post 12", "user 3", "the site
     * logo").
     *
     * @param  list<int> $except
     * @return list<string>
     */
    private function usedBy(int $attachmentId, array $except, Template $t): array
    {
        global $wpdb;
        $id = (string) $attachmentId;
        $file = (string) get_post_meta($attachmentId, '_wp_attached_file', true);
        $like = static fn (string $text): string => '%' . $wpdb->esc_like($text) . '%';
        $patterns = [$like('wp-image-' . $id), $like('"id":' . $id . ','), $like('"id":' . $id . '}')];
        if ('' !== $file) {
            // The path without its extension (or `-scaled`), so a sized copy (`photo-300x200.jpg`) counts too.
            $patterns[] = $like((string) preg_replace('/(-scaled)?\.[^.\/]+$/', '', $file));
        }
        $content = implode(' OR ', array_fill(0, count($patterns), 'post_content LIKE %s'))
            // A gallery's ids: `[gallery ids="1,2"]`, and the block editor's older `"ids":[1,2]`.
            . ' OR post_content REGEXP %s';
        $patterns[] = '(ids="|"ids": *\\[)([0-9, ]*,)? *' . $id . ' *(,|"|\\])';
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- built above
        $posts = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s"
            . " UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery'"
            . ' AND FIND_IN_SET(%s, meta_value)'
            . " UNION SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision', 'attachment')"
            . " AND ({$content})",
            $id,
            $id,
            ...$patterns,
        ));
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $posts = array_map('intval', is_array($posts) ? $posts : []);
        $parent = (int) get_post_field('post_parent', $attachmentId);
        if ($parent > 0) {
            $posts[] = $parent;
        }
        $users = [];
        foreach (array_values(array_unique(array_diff($posts, $except, [$attachmentId]))) as $post) {
            $users[] = 'post ' . $post;
        }
        $entity = $t->entity() ?? 'post';
        foreach (self::mediaMetaKeys($t) as $metaKey) {
            $table = _get_meta_table($entity);
            $column = 'user' === $entity ? 'user_id' : $entity . '_id';
            if (false === $table) {
                continue;
            }
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from WordPress
            $holders = $wpdb->get_col($wpdb->prepare(
                "SELECT {$column} FROM {$table} WHERE meta_key = %s AND meta_value = %s",
                $metaKey,
                $id,
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $holders = array_map('intval', is_array($holders) ? $holders : []);
            foreach (array_diff($holders, 'post' === $entity ? $except : []) as $holder) {
                if ('post' !== $entity || ! in_array('post ' . $holder, $users, true)) {
                    $users[] = $entity . ' ' . $holder;
                }
            }
        }
        $terms = $wpdb->get_col($wpdb->prepare(
            "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = 'thumbnail_id' AND meta_value = %s",
            $id,
        ));
        foreach (is_array($terms) ? $terms : [] as $term) {
            $users[] = 'term ' . (int) $term;
        }
        if ((int) get_option('site_icon') === $attachmentId) {
            $users[] = 'the site icon';
        }
        if ((int) get_option('site_logo') === $attachmentId || (int) get_theme_mod('custom_logo') === $attachmentId) {
            $users[] = 'the site logo';
        }

        return array_values(array_unique($users));
    }

    /**
     * The meta keys the template's `image` and `file` mappings write: `meta:` keys and ACF fields.
     *
     * @return list<string>
     */
    private static function mediaMetaKeys(Template $t): array
    {
        $keys = [];
        foreach ($t->fields() as $name => $mapping) {
            $name = (string) $name;
            if (! in_array($mapping['type'] ?? null, ['image', 'file'], true)) {
                continue;
            }
            foreach (['meta:', 'acf:'] as $prefix) {
                if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                    $keys[] = substr($name, strlen($prefix));
                }
            }
        }

        return $keys;
    }

    /**
     * @param  Row                                                     $row
     * @param  array<string, mixed>                                    $job
     * @param  list<array{field: string, before: mixed, after: mixed}> $changes
     * @return array{entity: string, action: string, job_id: int, template_id: string, schedule_id: ?string,
     *     owner: string, key: ?string, changes: list<array{field: string, before: mixed, after: mixed}>,
     *     rollback_of: int, parent_id?: int}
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
        ] + self::parentOf($row);
    }

    /**
     * A child's `parent_id` for its hooks (template-format.md §13.6, review Minor 6): the parent post its link names,
     * while the post keeps the link.
     *
     * @param  Row $row
     * @return array{parent_id?: int}
     */
    private static function parentOf(array $row): array
    {
        if (null === $row['childMap'] || null === $row['objectId']) {
            return [];
        }
        $parent = Owner::linkedParent($row['objectId'], $row['childMap']);

        return null === $parent ? [] : ['parent_id' => $parent];
    }

    /**
     * The warning of a post the journal can't show the import made, moved to the Trash (`trash`) or deleted with the
     * Trash turned off (`delete`).
     *
     * @return array{code: string, message: string}
     */
    private static function unconfirmedWarning(string $action): array
    {
        return 'trash' === $action ? [
            'code' => 'rollback_trashed',
            'message' => 'The import may not have finished creating it, so it was moved to the Trash, not deleted',
        ] : [
            'code' => 'rollback_deleted',
            'message' => 'The import may not have finished creating it; the Trash is turned off, so it was deleted',
        ];
    }

    /**
     * Deletes the created entity: what happened, for `record_removed`.
     *
     * @return string `trash` for a post moved to the Trash; `delete` for one deleted for good, and a user or term;
     *     `remove_from_site` for a user on a network, whose account is the network's: only this site's rollback
     *     undoes the import, so the user leaves this site and the account stays (Ruling 49).
     * @throws RuntimeException When WordPress doesn't delete it.
     */
    private static function deleteEntity(string $entity, int $id): string
    {
        if ('user' === $entity) {
            if (! function_exists('wp_delete_user')) {
                require_once ABSPATH . 'wp-admin/includes/user.php';
            }
            // On a network `wp_delete_user()` takes the user off the current site only (`wpmu_delete_user()` would
            // delete the account everywhere).
            if (! wp_delete_user($id)) {
                throw new RuntimeException('user: it could not be deleted');
            }
            return is_multisite() ? self::REMOVE_FROM_SITE : 'delete';
        }
        if ('term' === $entity) {
            $term = get_term($id);
            $deleted = $term instanceof WP_Term ? wp_delete_term($id, $term->taxonomy) : false;
            if (true !== $deleted) {
                $why = $deleted instanceof WP_Error ? ': ' . $deleted->get_error_message() : '';
                throw new RuntimeException('term: it could not be deleted' . $why);
            }
            return 'delete';
        }

        return self::trash($id);
    }

    /**
     * Moves a created post to the Trash, where it can still be brought back (Ruling 30): `trash`; or `delete` when the
     * Trash is turned off (`EMPTY_TRASH_DAYS` 0), and WordPress deleted it for good (Ruling 33).
     *
     * @throws RuntimeException When WordPress does neither.
     */
    private static function trash(int $id): string
    {
        if (! wp_trash_post($id) instanceof WP_Post) {
            throw new RuntimeException('post: it could not be moved to the Trash');
        }

        return get_post($id) instanceof WP_Post ? 'trash' : 'delete';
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
