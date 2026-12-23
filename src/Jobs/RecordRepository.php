<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Expressions\JsonValue;
use wpdb;

// The plugin's own table, read and written per record: nothing to cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * `fluximporter_records` (spec J2): one row per record a job read, keyed by `(job_id, seq)`.
 */
final class RecordRepository
{
    public const TABLE_SUFFIX = 'fluximporter_records';

    /** `page()`'s status for the rows that create, update or revert an entity, planned or written. */
    public const CHANGE = 'change';

    /** How many planned rows `parentChanges()` reads at a time. */
    private const PARENT_PAGE = 2000;

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Writes the record's row; a second write of the same `(job, seq)` replaces the first, so a step that runs a
     * record again leaves one row. Each change's `before` and `after` is cut to `RecordRow::MAX_CHANGE_BYTES` and each
     * message to `RecordRow::MAX_MESSAGE_LENGTH`, so one huge field can't make the row too large for the database.
     * False when the database refused the row (`lastError()` says why).
     */
    public function put(int $jobId, int $seq, RecordRow $row): bool
    {
        $t = $this->table();
        $entity = null === $row->entityId ? 'NULL' : (string) (int) $row->entityId;
        $after = null === $row->writeAfter ? 'NULL' : (string) (int) $row->writeAfter;
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "INSERT INTO {$t} (job_id, seq, status, source_key, entity_id, action, changes, errors, warnings,"
            . ' write_after, child_map, parent_key, children, updated_at)'
            // A record without a key keeps NULL, which `unkeyed()` counts (parity slice 8 fix round 1, C1).
            . " VALUES (%d, %d, %s, NULLIF(%s, ''), {$entity}, %s, %s, %s, %s, {$after}, NULLIF(%s, ''),"
            . " NULLIF(%s, ''), NULLIF(%s, ''), %s)"
            . ' ON DUPLICATE KEY UPDATE status = VALUES(status),'
            . ' source_key = VALUES(source_key), entity_id = VALUES(entity_id), action = VALUES(action),'
            . ' changes = VALUES(changes), errors = VALUES(errors), warnings = VALUES(warnings),'
            . ' write_after = VALUES(write_after), child_map = VALUES(child_map), parent_key = VALUES(parent_key),'
            . ' children = VALUES(children), updated_at = VALUES(updated_at)',
            $jobId,
            $seq,
            $row->status,
            $row->sourceKey ?? '',
            $row->action ?? '',
            JsonValue::encode(array_map([self::class, 'cutChange'], $row->changes)),
            JsonValue::encode(self::capped($row->errors, RecordRow::MAX_ERRORS, 'errors')),
            JsonValue::encode(self::capped($row->warnings, RecordRow::MAX_WARNINGS, 'warnings')),
            $row->childMap ?? '',
            $row->parentKey ?? '',
            null === $row->children ? '' : JsonValue::encode((object) $row->children),
            gmdate('Y-m-d H:i:s'),
        );

        return false !== $this->wpdb->query((string) $sql);
    }

    /**
     * Why the last `put()` failed, as the database said it.
     */
    public function lastError(): string
    {
        return (string) $this->wpdb->last_error;
    }

    /**
     * @phpstan-impure
     */
    public function find(int $jobId, int $seq): ?RecordRow
    {
        $t = $this->table();
        // @phpstan-ignore argument.type
        $sql = $this->wpdb->prepare("SELECT * FROM {$t} WHERE job_id = %d AND seq = %d", $jobId, $seq);
        $row = $this->wpdb->get_row((string) $sql, ARRAY_A);

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * The rows after `$afterSeq`, in order: all of them, those of one status, or `CHANGE`, the ones that create or
     * update an entity.
     *
     * @phpstan-impure
     * @return list<RecordRow>
     */
    public function page(int $jobId, int $afterSeq, int $limit, ?string $status = null): array
    {
        return $this->select('*', $jobId, $afterSeq, $limit, $status);
    }

    /**
     * As `page()`, without the rows' changes, which the log CSV doesn't show (parity slice 12): a page of a big job's
     * log stays small whatever its records changed.
     *
     * @phpstan-impure
     * @return list<RecordRow>
     */
    public function logPage(int $jobId, int $afterSeq, int $limit, ?string $status = null): array
    {
        $columns = 'seq, status, source_key, entity_id, action, errors, warnings, child_map, parent_key';

        return $this->select($columns, $jobId, $afterSeq, $limit, $status);
    }

    /**
     * @phpstan-impure
     * @return list<RecordRow>
     */
    private function select(string $columns, int $jobId, int $afterSeq, int $limit, ?string $status): array
    {
        $t = $this->table();
        [$where, $args] = self::filter($status);
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the filter adds its own.
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT {$columns} FROM {$t} WHERE job_id = %d AND seq > %d{$where} ORDER BY seq ASC LIMIT %d",
            ...[$jobId, $afterSeq, ...$args, max(1, $limit)],
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * Whether a row of the job before `$beforeSeq` plans to create the entity with the key (parity slice 11, spec D6):
     * a dry run's reference by import key to a post an earlier record of it would create counts as found. A child
     * template's references look among its own map's rows (`$childMap`), a template's among records' rows.
     *
     * @phpstan-impure
     */
    public function plannedCreate(int $jobId, int $beforeSeq, string $key, ?string $childMap = null): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT source_key FROM {$t} WHERE job_id = %d AND seq < %d AND source_key = %s AND status = %s"
            . ' AND action = %s AND child_map <=> NULLIF(%s, \'\') LIMIT 20',
            $jobId,
            $beforeSeq,
            $key,
            RecordRow::PLANNED,
            'create',
            $childMap ?? '',
        );

        // The column compares without case; a key is matched as written.
        return in_array($key, array_map('strval', (array) $this->wpdb->get_col((string) $sql)), true);
    }

    /**
     * The parents a dry run's rows from `$fromSeq` up to `$beforeSeq` plan to write (Ruling 60, I-N1): for each
     * planned row of an existing entity with a change of `$field` to an ID or to none (0), `[entity ID, new parent]`,
     * in record order.
     * The real run has written them by then, so a dry run reads them over the site to answer as it will.
     *
     * @phpstan-impure
     * @return list<array{0: int, 1: int}>
     */
    public function parentChanges(int $jobId, int $fromSeq, int $beforeSeq, string $field): array
    {
        $t = $this->table();
        $out = [];
        // A page at a time, and only what is read, so a long dry run's rows never sit in memory together (m-a).
        for ($at = $fromSeq; $at < $beforeSeq; $at = $last + 1) {
            $sql = $this->wpdb->prepare(
                // @phpstan-ignore argument.type
                "SELECT seq, entity_id, changes FROM {$t} WHERE job_id = %d AND seq >= %d AND seq < %d AND status = %s"
                . ' AND entity_id IS NOT NULL AND child_map IS NULL AND changes LIKE %s ORDER BY seq ASC LIMIT %d',
                $jobId,
                $at,
                $beforeSeq,
                RecordRow::PLANNED,
                '%' . $this->wpdb->esc_like('"' . $field . '"') . '%',
                self::PARENT_PAGE,
            );
            $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
            if (! is_array($rows) || [] === $rows) {
                break;
            }
            $last = $at;
            foreach ($rows as $row) {
                $last = (int) $row['seq'];
                $changes = json_decode((string) ($row['changes'] ?? ''), true);
                foreach (is_array($changes) ? $changes : [] as $change) {
                    if (! is_array($change) || $field !== ($change['field'] ?? null)) {
                        continue;
                    }
                    // An empty parent is the top level; a post a dry run would create first has no ID yet.
                    $after = $change['after'] ?? null;
                    if (null === $after || is_int($after)) {
                        $out[] = [(int) $row['entity_id'], (int) $after];
                    }
                }
            }
            if (count($rows) < self::PARENT_PAGE) {
                break;
            }
        }

        return $out;
    }

    /**
     * The failed rows before `$beforeSeq` with no key (parity slice 8, spec M8): records whose key couldn't be read.
     * A row saved before fix round 1 kept an empty key in place of NULL, so both count.
     */
    public function unkeyed(int $jobId, int $beforeSeq): int
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT COUNT(*) FROM {$t} WHERE job_id = %d AND seq < %d AND status = %s"
            // A child without a key never stops the missing phase (template-format.md §13.3).
            . " AND (source_key IS NULL OR source_key = '') AND child_map IS NULL",
            $jobId,
            $beforeSeq,
            RecordRow::FAILED,
        );

        return (int) $this->wpdb->get_var((string) $sql);
    }

    /**
     * Which of the candidate posts the job has a row for (parity slice 8, spec M10; fix round 1, I2, I3): `imported`,
     * those a first-pass row (before `$fromSeq`) reached, by the post's id or by the exact key, so a key the feed
     * re-cased still names its post; `own`, those the missing phase itself has a row for (a resumed step's).
     *
     * @param  list<array{id: int, key: string}> $candidates
     * @return array{imported: list<int>, own: list<int>}
     */
    public function seen(int $jobId, int $fromSeq, array $candidates): array
    {
        $out = ['imported' => [], 'own' => []];
        if ([] === $candidates) {
            return $out;
        }
        $t = $this->table();
        $ids = array_column($candidates, 'id');
        $in = implode(', ', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d an id
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT entity_id, MAX(seq >= %d) AS own, MIN(seq) < %d AS imported FROM {$t}"
            . " WHERE job_id = %d AND child_map IS NULL AND entity_id IN ({$in}) GROUP BY entity_id",
            $fromSeq,
            $fromSeq,
            $jobId,
            ...$ids,
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (1 === (int) $row['imported']) {
                $out['imported'][] = (int) $row['entity_id'];
            }
            if (1 === (int) $row['own']) {
                $out['own'][] = (int) $row['entity_id'];
            }
        }
        $keys = $this->seenKeys($jobId, $fromSeq, array_column($candidates, 'key'));
        foreach ($candidates as $candidate) {
            if (in_array($candidate['key'], $keys, true) && ! in_array($candidate['id'], $out['imported'], true)) {
                $out['imported'][] = $candidate['id'];
            }
        }

        return $out;
    }

    /**
     * Which of `$keys` a row of the job before `$beforeSeq` has, as stored.
     *
     * @param  list<string> $keys
     * @return list<string>
     */
    private function seenKeys(int $jobId, int $beforeSeq, array $keys): array
    {
        if ([] === $keys) {
            return [];
        }
        $t = $this->table();
        $in = implode(', ', array_fill(0, count($keys), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s a key
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT DISTINCT source_key FROM {$t} WHERE job_id = %d AND seq < %d AND child_map IS NULL"
            . " AND source_key IN ({$in})",
            $jobId,
            $beforeSeq,
            ...$keys,
        );

        return array_values(array_map('strval', (array) $this->wpdb->get_col((string) $sql)));
    }

    /**
     * The rows from `$fromSeq` on, by seq (parity slice 8 fix round 1, I2): what a stopped step of the missing phase
     * saved past the phase's saved `rows`. Few: at most one step's work.
     *
     * @phpstan-impure
     * @return array<int, RecordRow>
     */
    public function from(int $jobId, int $fromSeq): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE job_id = %d AND seq >= %d ORDER BY seq ASC",
            $jobId,
            $fromSeq,
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['seq']] = self::decode($row);
        }

        return $out;
    }

    /**
     * Whether another child of the map took the key earlier in the job (template-format.md §13.1,
     * `child_key_repeated`): a row of the map with the key before `$beforeSeq`, whatever its status.
     *
     * @phpstan-impure
     */
    public function childKeyTaken(int $jobId, string $map, string $key, int $beforeSeq): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT source_key FROM {$t} WHERE job_id = %d AND source_key = %s AND child_map = %s AND seq < %d"
            // A child refused as repeated takes no key (EmDash's `repeatedChild`).
            . ' AND errors NOT LIKE %s LIMIT 20',
            $jobId,
            $key,
            $map,
            $beforeSeq,
            '%' . $this->wpdb->esc_like('child_key_repeated') . '%',
        );

        // The column compares without case; a key is matched as written.
        return in_array($key, array_map('strval', (array) $this->wpdb->get_col((string) $sql)), true);
    }

    /**
     * Which of `$keys` a child row of the map has in the seq range `[$fromSeq, $beforeSeq)`, as stored: the children
     * the feed had (the first pass) or the ones a step decided already (template-format.md §13.4).
     *
     * @param  list<string> $keys
     * @return list<string>
     */
    public function childKeys(int $jobId, string $map, int $fromSeq, int $beforeSeq, array $keys): array
    {
        if ([] === $keys) {
            return [];
        }
        $t = $this->table();
        $in = implode(', ', array_fill(0, count($keys), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s a key
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT DISTINCT source_key FROM {$t} WHERE job_id = %d AND child_map = %s AND seq >= %d AND seq < %d"
            . " AND source_key IN ({$in})",
            $jobId,
            $map,
            $fromSeq,
            $beforeSeq,
            ...$keys,
        );
        $found = array_values(array_map('strval', (array) $this->wpdb->get_col((string) $sql)));

        return array_values(array_filter($keys, static fn (string $key): bool => in_array($key, $found, true)));
    }

    /**
     * The parent rows from `$fromSeq` up to `$beforeSeq` that read the map's children (template-format.md §13.4
     * "Which parents"), at most `$limit`, by seq.
     *
     * @phpstan-impure
     * @return list<RecordRow>
     */
    public function parentsReading(int $jobId, string $map, int $fromSeq, int $beforeSeq, int $limit): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE job_id = %d AND seq >= %d AND seq < %d AND child_map IS NULL"
            . ' AND children LIKE %s ORDER BY seq ASC LIMIT %d',
            $jobId,
            $fromSeq,
            $beforeSeq,
            // The map as a key, never as a stored value (`"read"`, `"keyless"`; review Minor 5).
            '%' . $this->wpdb->esc_like('"' . $map . '":') . '%',
            max(1, $limit),
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $decoded = self::decode($row);
            if (isset($decoded->children[$map])) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    /**
     * Of the entities, those a rollback job removed or plans to remove (`delete`, reverted or planned): what it has
     * taken off a parent it created before reaching it (template-format.md §13.5, review I1).
     *
     * @phpstan-impure
     * @param  list<int> $entityIds
     * @return list<int>
     */
    public function removedBy(int $jobId, array $entityIds): array
    {
        if ([] === $entityIds) {
            return [];
        }
        $t = $this->table();
        $in = implode(', ', array_fill(0, count($entityIds), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per id in $in
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT entity_id FROM {$t} WHERE job_id = %d AND action = 'delete'"
            . " AND status IN ('reverted', 'planned') AND entity_id IN ({$in})",
            $jobId,
            ...$entityIds,
        );
        $found = $this->wpdb->get_col((string) $sql);

        return array_values(array_map('intval', is_array($found) ? $found : []));
    }

    /**
     * How many rows the job has, all or of one status (or `CHANGE`).
     *
     * @phpstan-impure
     */
    public function count(int $jobId, ?string $status = null): int
    {
        $t = $this->table();
        [$where, $args] = self::filter($status);
        // @phpstan-ignore argument.type
        $sql = $this->wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE job_id = %d{$where}", ...[$jobId, ...$args]);

        return (int) $this->wpdb->get_var((string) $sql);
    }

    /**
     * The templates (as the import jobs stored them) under which this site created user `$userId` with key `$key`,
     * in an import a rollback on this site then undid by taking the user away (Ruling 51): this site's own proof that
     * the network user was its import's, before an import adds them back. Newest first; empty when there is none.
     *
     * @return list<string> Each import job's `template` JSON.
     */
    public function removedUserTemplates(int $userId, string $key): array
    {
        $t = $this->table();
        $jobs = $this->wpdb->prefix . JobRepository::TABLE_SUFFIX;
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT i.template FROM {$t} back JOIN {$jobs} rb ON rb.id = back.job_id"
            . " JOIN {$jobs} i ON i.id = CAST(rb.source_ref AS UNSIGNED)"
            . " JOIN {$t} made ON made.job_id = i.id AND made.entity_id = back.entity_id"
            . " WHERE back.entity_id = %d AND back.status = %s AND back.action = 'delete'"
            . " AND rb.kind = 'rollback' AND rb.dry_run = 0"
            . " AND i.kind = 'import' AND i.dry_run = 0 AND i.entity = 'user'"
            . ' AND made.status = %s AND made.source_key = %s'
            . ' ORDER BY back.job_id DESC LIMIT 10',
            $userId,
            RecordRow::REVERTED,
            RecordRow::CREATED,
            $key,
        );
        $templates = $this->wpdb->get_col((string) $sql);

        return array_values(array_map('strval', is_array($templates) ? $templates : []));
    }

    /**
     * The entities of the job's rows with the action that are planned or done (a rollback's deletes, spec R8).
     *
     * @phpstan-impure
     * @return list<int>
     */
    public function entityIds(int $jobId, string $action): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT entity_id FROM {$t} WHERE job_id = %d AND action = %s AND entity_id IS NOT NULL"
            . " AND status IN ('planned', 'writing', 'reverted')",
            $jobId,
            $action,
        );
        $ids = $this->wpdb->get_col((string) $sql);

        return array_values(array_map('intval', is_array($ids) ? $ids : []));
    }

    /**
     * Each entity's latest import (WordPress Task 31; EmDash's `entries/info`): its newest row of a real job whose
     * template writes `$entity`, in one query. Dry runs write nothing, so they never count; a job deleted by retention
     * takes its rows with it, and one it has started deleting no longer counts. The latest is the last row written, as
     * EmDash's `entry-info.ts` orders them (`updatedAt desc`), so of two runs that overlap the one that wrote the
     * entity last is named; rows of one second are told apart by the later job, then the later record. An entity
     * without such a row is left out.
     *
     * Each id is its own `ORDER BY ... LIMIT 1` part of a `UNION ALL`, which reads the `(entity_id, updated_at)` key
     * from its newest end and stops at the first row of a real job: MySQL 5.5 has no window functions.
     *
     * @param  list<int> $ids
     * @return array<int, array{jobId: int, kind: string, status: string, at: string, key: ?string,
     *     templateId: string, template: ?string, origin: string, schedule: ?string, sourceKind: string,
     *     sourceRef: string}> By entity id, in the order asked.
     */
    public function latestForEntities(string $entity, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0,
        )));
        if ([] === $ids) {
            return [];
        }
        $t = $this->table();
        $jobs = $this->wpdb->prefix . JobRepository::TABLE_SUFFIX;
        $templates = $this->wpdb->prefix . 'fluximporter_templates';
        $schedules = $this->wpdb->prefix . 'fluximporter_schedules';
        $one = '(SELECT r.entity_id, r.job_id, r.status, r.source_key, r.updated_at, j.kind, j.template_id, j.origin,'
            . ' j.source_kind, j.source_ref, t.name AS template_name, s.name AS schedule_name'
            . " FROM {$t} r JOIN {$jobs} j ON j.id = r.job_id"
            . " LEFT JOIN {$templates} t ON t.id = j.template_id AND j.template_id <> ''"
            . " LEFT JOIN {$schedules} s ON s.id = j.schedule_id AND j.origin = 'schedule'"
            . ' WHERE r.entity_id = %d AND j.dry_run = 0 AND j.entity = %s'
            . ' AND (j.stats IS NULL OR j.stats NOT LIKE %s)'
            . ' ORDER BY r.updated_at DESC, r.job_id DESC, r.seq DESC LIMIT 1)';
        // A job retention has started deleting (`Retention::prune` marks its stats first) is going: EmDash skips it.
        $purging = '%' . $this->wpdb->esc_like('"purging":true') . '%';
        $args = [];
        foreach ($ids as $id) {
            $args[] = $id;
            $args[] = $entity;
            $args[] = $purging;
        }
        $union = implode(' UNION ALL ', array_fill(0, count($ids), $one));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- three placeholders a part, one part an id
        $sql = $this->wpdb->prepare($union, ...$args); // @phpstan-ignore argument.type
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        $found = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $found[(int) $row['entity_id']] = [
                'jobId' => (int) $row['job_id'],
                'kind' => (string) $row['kind'],
                'status' => (string) $row['status'],
                'at' => gmdate('Y-m-d\TH:i:s.000\Z', (int) self::time($row['updated_at'] ?? null)),
                'key' => '' === (string) ($row['source_key'] ?? '') ? null : (string) $row['source_key'],
                'templateId' => (string) $row['template_id'],
                'template' => null === ($row['template_name'] ?? null) ? null : (string) $row['template_name'],
                'origin' => (string) $row['origin'],
                'schedule' => null === ($row['schedule_name'] ?? null) ? null : (string) $row['schedule_name'],
                'sourceKind' => (string) $row['source_kind'],
                'sourceRef' => (string) $row['source_ref'],
            ];
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $out[$id] = $found[$id];
            }
        }

        return $out;
    }

    public function deleteJob(int $jobId): void
    {
        $this->wpdb->delete($this->table(), ['job_id' => $jobId], ['%d']);
    }

    /**
     * Deletes up to `$limit` of the job's rows; returns how many went (retention, parity slice 7 spec R13).
     */
    public function deleteSome(int $jobId, int $limit): int
    {
        $t = $this->table();
        // @phpstan-ignore argument.type
        $sql = $this->wpdb->prepare("DELETE FROM {$t} WHERE job_id = %d LIMIT %d", $jobId, max(1, $limit));
        $deleted = $this->wpdb->query((string) $sql);

        return is_int($deleted) ? $deleted : 0;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private static function filter(?string $status): array
    {
        if (null === $status) {
            return ['', []];
        }
        if (self::CHANGE === $status) {
            return [
                " AND (status IN ('created', 'updated', 'reverted', 'removed') OR (status = 'planned'"
                . " AND action IN ('create', 'update', 'delete', 'restore', 'recover', 'trash', 'unpublish')))",
                [],
            ];
        }

        return [' AND status = %s', [$status]];
    }

    /**
     * At most `$max` entries; past that, the last says how many more there were.
     *
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function capped(array $items, int $max, string $what): array
    {
        $items = array_map(static function (array $item): array {
            $item['message'] = self::cut((string) $item['message']);
            return $item;
        }, $items);
        if (count($items) <= $max) {
            return $items;
        }
        $kept = array_slice($items, 0, $max - 1);
        $kept[] = [
            'code' => 'truncated',
            'message' => sprintf('%d more %s not kept', count($items) - $max + 1, $what),
        ];

        return $kept;
    }

    /**
     * EmDash's `MAX_RECORD_MESSAGE_LENGTH`: a longer message keeps its first characters and an ellipsis.
     */
    private static function cut(string $message): string
    {
        return mb_strlen($message) <= RecordRow::MAX_MESSAGE_LENGTH
            ? $message
            : mb_substr($message, 0, RecordRow::MAX_MESSAGE_LENGTH - 1) . '…';
    }

    /**
     * The change with a `before` or `after` whose JSON is over `RecordRow::MAX_CHANGE_BYTES` cut to that many bytes of
     * its text, ending in an ellipsis.
     *
     * @param  array{field: string, before: mixed, after: mixed} $change
     * @return array{field: string, before: mixed, after: mixed}
     */
    private static function cutChange(array $change): array
    {
        foreach (['before', 'after'] as $side) {
            $value = $change[$side];
            if (null === $value || strlen(JsonValue::encode($value)) <= RecordRow::MAX_CHANGE_BYTES) {
                continue;
            }
            $text = is_string($value) ? $value : JsonValue::encode($value);
            $change[$side] = mb_strcut($text, 0, RecordRow::MAX_CHANGE_BYTES - 3) . '…';
        }

        return $change;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function decode(array $row): RecordRow
    {
        $list = static function (mixed $json): array {
            $value = is_string($json) && '' !== $json ? json_decode($json, true) : [];
            return is_array($value) ? array_values($value) : [];
        };

        return new RecordRow(
            (string) $row['status'],
            '' === (string) ($row['source_key'] ?? '') ? null : (string) $row['source_key'],
            in_array((string) ($row['entity_id'] ?? ''), ['', '0'], true) ? null : (int) $row['entity_id'],
            '' === (string) ($row['action'] ?? '') ? null : (string) $row['action'],
            $list($row['changes'] ?? null),
            $list($row['errors'] ?? null),
            $list($row['warnings'] ?? null),
            (int) $row['seq'],
            null === ($row['write_after'] ?? null) ? null : (int) $row['write_after'],
            self::time($row['updated_at'] ?? null),
            '' === (string) ($row['child_map'] ?? '') ? null : (string) $row['child_map'],
            '' === (string) ($row['parent_key'] ?? '') ? null : (string) $row['parent_key'],
            self::children($row['children'] ?? null),
        );
    }

    /**
     * A parent row's maps read, as stored, or null.
     *
     * @return array<string, string>|null
     */
    private static function children(mixed $json): ?array
    {
        $value = is_string($json) && '' !== $json ? json_decode($json, true) : null;
        if (! is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $map => $read) {
            $out[(string) $map] = (string) $read;
        }

        return $out;
    }

    /**
     * A row's `updated_at` (UTC) in Unix seconds.
     */
    private static function time(mixed $at): ?int
    {
        $time = is_string($at) && '' !== $at ? strtotime($at . ' UTC') : false;

        return false === $time ? null : $time;
    }
}
