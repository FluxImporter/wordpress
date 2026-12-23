<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\Template;
use wpdb;

// The plugin's own table, written around every real write: nothing to cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * The run journal (`fluximporter_journal`, spec R1-R4): one row per real import and entity, written before the job's
 * first write to it (`begin`, first touch wins) and finished after each write (`wrote`), so a rollback knows what the
 * entity held before the import and whether it changed since. Rows read in camelCase with JSON decoded.
 *
 * @phpstan-import-type Scope from EntitySnapshot
 * @phpstan-import-type Snapshot from EntitySnapshot
 * @phpstan-type Row array{
 *     id: int,
 *     jobId: int,
 *     seq: int,
 *     kind: string,
 *     entity: string,
 *     objectId: ?int,
 *     sourceKey: ?string,
 *     scope: Scope,
 *     prior: Snapshot|null,
 *     written: array<string, string>|null,
 *     childMap: ?string,
 *     parentKey: ?string
 * }
 */
final class Journal
{
    public const TABLE_SUFFIX = 'fluximporter_journal';

    /** The job created the entity: rolling back deletes it. */
    public const CREATE = 'create';

    /** The job updated the entity: rolling back puts its prior values back. */
    public const UPDATE = 'update';

    /** The job's missing phase trashed or unpublished the entity (slice 8): rolling back brings it back. */
    public const REMOVE = 'remove';

    /** The job created the attachment (Task 12): rolling back deletes it when nothing uses it. */
    public const ATTACHMENT = 'attachment';

    /** A row's JSON is at most this many bytes (EmDash's `MAX_JOURNAL_BYTES`, spec R4). */
    public const MAX_BYTES = 1048576;

    /**
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null $prefixes The registry's by default.
     */
    public function __construct(private readonly wpdb $wpdb, private readonly ?array $prefixes = null)
    {
    }

    /**
     * Write-ahead (spec R3): stores what the entity holds before the job's write, or that it doesn't exist yet
     * (`$objectId` null). A row already there is kept as it is: the job's first touch wins (EmDash), so a retried write
     * never journals what an earlier, partly landed write left. Returns the error that refuses the record when the
     * snapshot can't be kept (`journal_too_large`, `journal_not_saved`), else null.
     *
     * @return array{field: string, code: string, message: string}|null
     */
    public function begin(
        int $jobId,
        int $seq,
        Template $t,
        string $key,
        ?int $objectId,
        string $kind = self::UPDATE,
        ?string $parentKey = null
    ): ?array {
        $entity = $t->entity() ?? 'post';
        $rowKey = self::keyOf($t, $key);
        if (null !== $this->find($jobId, $rowKey)) {
            return null;
        }
        $scope = EntitySnapshot::scope($t, $this->prefixes);
        $prior = null;
        if (null === $objectId) {
            $kind = self::CREATE;
        } else {
            $prior = EntitySnapshot::read($entity, $objectId, $scope);
            if (null === $prior) {
                // Gone since the plan read it: the write will say so.
                return null;
            }
        }
        $priorJson = null === $prior ? null : JsonValue::encode($prior);
        $bytes = strlen($priorJson ?? '') + strlen($key);
        if ($bytes > self::MAX_BYTES) {
            return [
                'field' => 'key',
                'code' => 'journal_too_large',
                'message' => sprintf(
                    'Not imported: what the entity holds now is %d bytes, more than the journal keeps (%d), so a '
                    . 'rollback could not restore it',
                    $bytes,
                    self::MAX_BYTES,
                ),
            ];
        }
        $now = gmdate('Y-m-d H:i:s');
        // An id is above 0, so 0 stands for none (NULL).
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "INSERT INTO {$this->table()} (job_id, seq, row_key, kind, entity, object_id, source_key, scope, prior,"
            . ' written, child_map, parent_key, created_at, updated_at)'
            . " VALUES (%d, %d, %s, %s, %s, NULLIF(%d, 0), %s, %s, %s, NULL, NULLIF(%s, ''), NULLIF(%s, ''), %s, %s)"
            . ' ON DUPLICATE KEY UPDATE updated_at = updated_at',
            $jobId,
            $seq,
            $rowKey,
            $kind,
            $entity,
            $objectId ?? 0,
            $key,
            JsonValue::encode($scope),
            $priorJson ?? '',
            $t->childMap() ?? '',
            $parentKey ?? '',
            $now,
            $now,
        );
        if (false === $this->wpdb->query((string) $sql)) {
            // Without its pre-image the entity couldn't be rolled back: it isn't written (as Ruling 26's rows).
            return [
                'field' => 'key',
                'code' => 'journal_not_saved',
                'message' => 'Not imported: the journal a rollback reads could not be saved: '
                    . ('' !== $this->wpdb->last_error ? $this->wpdb->last_error : 'the database refused it'),
            ];
        }

        return null;
    }

    /**
     * After the job's write to the entity (spec R3): its id, and the fingerprints of what it holds now, which a
     * rollback compares to tell whether it changed since.
     */
    public function wrote(int $jobId, Template $t, string $key, int $objectId): void
    {
        $entity = $t->entity() ?? 'post';
        $stored = $this->find($jobId, self::keyOf($t, $key));
        if (null === $stored) {
            return;
        }
        $now = EntitySnapshot::read($entity, $objectId, $stored['scope']);
        if (null === $now) {
            return;
        }
        $created = self::CREATE === $stored['kind'];
        $saved = $this->wpdb->update(
            $this->table(),
            [
                'object_id' => $objectId,
                'written' => JsonValue::encode(EntitySnapshot::fingerprints($now, $created && 'post' === $entity)),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['id' => $stored['id']],
            ['%d', '%s', '%s'],
            ['%d'],
        );
        if (false === $saved) {
            // Safe: a row without `written` keeps its entity at rollback. Said, so the site's log shows why.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log(sprintf(
                'Flux Importer: job %d: the journal could not note the write of %s %d: %s',
                $jobId,
                $entity,
                $objectId,
                $this->wpdb->last_error,
            ));
        }
    }

    /**
     * Deletes the job's write-ahead row for the key while it holds no written state: no write of the job's landed, so
     * a rollback has nothing of it to undo (EmDash's `dropJournal`; parity slice 8 fix round 1).
     */
    public function drop(int $jobId, Template $t, string $key): void
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "DELETE FROM {$this->table()} WHERE job_id = %d AND row_key = %s AND written IS NULL",
            $jobId,
            self::keyOf($t, $key),
        );
        $this->wpdb->query((string) $sql);
    }

    /**
     * Whether a journal row of a job other than `$exceptJobId` names the entity: another import wrote it.
     *
     * @phpstan-impure
     */
    public function namedByOthers(string $entity, int $objectId, int $exceptJobId): bool
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT COUNT(*) FROM {$this->table()} WHERE entity = %s AND object_id = %d AND job_id <> %d",
            $entity,
            $objectId,
            $exceptJobId,
        );

        return (int) $this->wpdb->get_var((string) $sql) > 0;
    }

    /**
     * When the job's row was begun (Unix seconds): just before the job's first write to its entity.
     *
     * @phpstan-impure
     */
    public function begunAt(int $rowId): ?int
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT created_at FROM {$this->table()} WHERE id = %d",
            $rowId,
        );
        $at = $this->wpdb->get_var((string) $sql);
        $seconds = is_string($at) ? strtotime($at . ' UTC') : false;

        return false === $seconds ? null : $seconds;
    }

    /**
     * An attachment the job created (`MediaImporter` calls it as it stores one, parity slice 9): a rollback deletes it
     * when nothing uses it.
     */
    public function attachment(int $jobId, int $seq, int $attachmentId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "INSERT IGNORE INTO {$this->table()} (job_id, seq, row_key, kind, entity, object_id, scope,"
            . ' created_at, updated_at) VALUES (%d, %d, %s, %s, %s, %d, %s, %s, %s)',
            $jobId,
            $seq,
            self::rowKey(self::ATTACHMENT, (string) $attachmentId),
            self::ATTACHMENT,
            self::ATTACHMENT,
            $attachmentId,
            JsonValue::encode(['meta' => [], 'taxonomies' => []]),
            $now,
            $now,
        );
        $this->wpdb->query((string) $sql);
    }

    /**
     * The attachments the job created, among `$ids` (all of them when null).
     *
     * @param  list<int>|null $ids
     * @return list<int>
     */
    public function attachments(int $jobId, ?array $ids = null): array
    {
        if ([] === $ids) {
            return [];
        }
        $in = null === $ids ? '' : ' AND object_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT object_id FROM {$this->table()} WHERE job_id = %d AND kind = %s{$in}",
            $jobId,
            self::ATTACHMENT,
        );
        $found = $this->wpdb->get_col((string) $sql);

        return array_values(array_map('intval', is_array($found) ? $found : []));
    }

    /**
     * The job's rows newest first, after the row id `$beforeId` (0: from the newest): its entities, or its
     * attachments. Newest is the highest `seq`, then the highest id (parity slice 15): a record's journal rows follow
     * its records' order, and a cascade's children, which get the seqs just before their parent's, are undone after
     * the parent they link to (template-format.md §13.5, review I1).
     *
     * @phpstan-impure
     * @return list<Row>
     */
    public function next(int $jobId, bool $attachments, int $beforeId, int $limit): array
    {
        $kind = $attachments ? '=' : '<>';
        $at = 0;
        if ($beforeId > 0) {
            // @phpstan-ignore argument.type
            $sql = $this->wpdb->prepare("SELECT seq FROM {$this->table()} WHERE id = %d", $beforeId);
            $at = (int) $this->wpdb->get_var((string) $sql);
        }
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$this->table()} WHERE job_id = %d AND kind {$kind} %s"
            . ' AND (%d = 0 OR seq < %d OR (seq = %d AND id < %d)) ORDER BY seq DESC, id DESC LIMIT %d',
            $jobId,
            self::ATTACHMENT,
            $beforeId,
            $at,
            $at,
            $beforeId,
            max(1, $limit),
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * The job's row for the entity, if any.
     *
     * @phpstan-impure
     * @return Row|null
     */
    public function forObject(int $jobId, string $entity, int $objectId): ?array
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$this->table()} WHERE job_id = %d AND entity = %s AND object_id = %d LIMIT 1",
            $jobId,
            $entity,
            $objectId,
        );
        $row = $this->wpdb->get_row((string) $sql, ARRAY_A);

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * The import record number (`seq`) of each journal row id given, by id; an id without a row is left out. A
     * rollback's record rows are keyed by journal row id, so its log names the import's records (parity slice 12).
     *
     * @phpstan-impure
     * @param  list<int> $ids
     * @return array<int, int>
     */
    public function seqs(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ([] === $ids) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($ids), '%d'));
        // One %d an id, in $in.
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT id, seq FROM {$this->table()} WHERE id IN ({$in})",
            ...$ids,
        );
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        $seqs = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $seqs[(int) $row['id']] = (int) $row['seq'];
        }

        return $seqs;
    }

    /**
     * How many rows the job has.
     *
     * @phpstan-impure
     */
    public function count(int $jobId): int
    {
        // @phpstan-ignore argument.type
        $sql = $this->wpdb->prepare("SELECT COUNT(*) FROM {$this->table()} WHERE job_id = %d", $jobId);

        return (int) $this->wpdb->get_var((string) $sql);
    }

    /**
     * After a rollback put an entity back: the newest earlier import whose row says it created the post gets the
     * post's new `post_modified_gmt`, when the post is again as that import left it, so rolling back newest first
     * chains (EmDash's link hand-over, spec §4). The post is read in that import's own scope.
     */
    public function handOver(string $entity, int $objectId, int $exceptJobId): void
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$this->table()} WHERE entity = %s AND object_id = %d AND job_id <> %d"
            . ' AND written IS NOT NULL ORDER BY id DESC LIMIT 1',
            $entity,
            $objectId,
            $exceptJobId,
        );
        $row = $this->wpdb->get_row((string) $sql, ARRAY_A);
        if (! is_array($row)) {
            return;
        }
        $earlier = self::decode($row);
        $written = $earlier['written'] ?? [];
        $after = EntitySnapshot::read($entity, $objectId, $earlier['scope']);
        if (null === $after) {
            return;
        }
        $now = EntitySnapshot::fingerprints($after, true);
        if (! isset($written['modified'], $now['modified']) || $written['modified'] === $now['modified']) {
            return;
        }
        if ([] !== EntitySnapshot::changedParts($written, $now, true)) {
            return;
        }
        $written['modified'] = $now['modified'];
        $this->wpdb->update(
            $this->table(),
            ['written' => JsonValue::encode($written)],
            ['id' => $earlier['id']],
            ['%s'],
            ['%d'],
        );
    }

    /**
     * Deletes up to `$limit` of the job's rows; returns how many went (retention, spec R13).
     */
    public function deleteSome(int $jobId, int $limit): int
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "DELETE FROM {$this->table()} WHERE job_id = %d LIMIT %d",
            $jobId,
            max(1, $limit),
        );
        $deleted = $this->wpdb->query((string) $sql);

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * The row's unique key within its job: the entity type and the record key, hashed to fit an index.
     */
    public static function rowKey(string $entity, string $key): string
    {
        return md5($entity . "\0" . $key);
    }

    /**
     * The row key of the template's entity with the key: a child template's keys are its map's (parity slice 15), so
     * a child never shares a row with its parent or another map's child of the same key.
     */
    /**
     * Whether the job created the entity of that type and record key (a parent's journal row, parity slice 15).
     *
     * @phpstan-impure
     */
    public function created(int $jobId, string $entity, string $key): bool
    {
        return self::CREATE === ($this->find($jobId, self::rowKey($entity, $key))['kind'] ?? null);
    }

    public static function keyOf(Template $t, string $key): string
    {
        $map = $t->childMap();

        return self::rowKey(($t->entity() ?? 'post') . (null === $map ? '' : "\0child:" . $map), $key);
    }

    /**
     * @phpstan-impure
     * @return Row|null
     */
    private function find(int $jobId, string $rowKey): ?array
    {
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$this->table()} WHERE job_id = %d AND row_key = %s",
            $jobId,
            $rowKey,
        );
        $row = $this->wpdb->get_row((string) $sql, ARRAY_A);

        return is_array($row) ? self::decode($row) : null;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * @param  array<string, mixed> $row
     * @return Row
     */
    private static function decode(array $row): array
    {
        $json = static function (mixed $text): mixed {
            return is_string($text) && '' !== $text ? json_decode($text, true) : null;
        };
        $scope = $json($row['scope'] ?? null);
        $prior = $json($row['prior'] ?? null);
        $written = $json($row['written'] ?? null);
        $entity = (string) $row['entity'];
        $strings = static fn (mixed $list): array => array_values(array_map('strval', (array) $list));
        // A row journalled before Ruling 32 kept every core field.
        $core = isset($scope['core']) ? $strings($scope['core']) : (EntitySnapshot::CORE[$entity] ?? []);

        /** @var Row */
        return [
            'id' => (int) $row['id'],
            'jobId' => (int) $row['job_id'],
            'seq' => (int) $row['seq'],
            'kind' => (string) $row['kind'],
            'entity' => (string) $row['entity'],
            'objectId' => null === ($row['object_id'] ?? null) ? null : (int) $row['object_id'],
            'sourceKey' => null === ($row['source_key'] ?? null) ? null : (string) $row['source_key'],
            'scope' => [
                'core' => $core,
                'meta' => $strings($scope['meta'] ?? []),
                'acf' => array_map('strval', (array) ($scope['acf'] ?? [])),
                'taxonomies' => $strings($scope['taxonomies'] ?? []),
                'unjournaled' => $strings($scope['unjournaled'] ?? []),
            ],
            'prior' => is_array($prior) ? self::snapshot($prior) : null,
            'written' => is_array($written) ? array_map('strval', $written) : null,
            'childMap' => '' === (string) ($row['child_map'] ?? '') ? null : (string) $row['child_map'],
            'parentKey' => '' === (string) ($row['parent_key'] ?? '') ? null : (string) $row['parent_key'],
        ];
    }

    /**
     * A stored snapshot, its JSON objects back as PHP arrays (an empty object reads back as an empty list).
     *
     * @param  array<string, mixed> $prior
     * @return Snapshot
     */
    private static function snapshot(array $prior): array
    {
        $snapshot = [
            'core' => (array) ($prior['core'] ?? []),
            'meta' => array_map(
                static fn (mixed $values): array => array_values(array_map('strval', (array) $values)),
                (array) ($prior['meta'] ?? []),
            ),
            'terms' => array_map(
                static fn (mixed $ids): array => array_values(array_map('intval', (array) $ids)),
                (array) ($prior['terms'] ?? []),
            ),
        ];
        if (isset($prior['modified'])) {
            $snapshot['modified'] = (string) $prior['modified'];
        }

        return $snapshot;
    }
}
