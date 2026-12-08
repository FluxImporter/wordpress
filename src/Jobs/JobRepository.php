<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Expressions\JsonValue;
use wpdb;

// The plugin's own table, written after every record: nothing to cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * `fluximporter_jobs` (spec J1). Rows read in camelCase, with JSON columns decoded and times in ISO 8601 UTC. Writes
 * name columns; a write can be fenced by the step's lease and by the statuses it may change, so a step that lost its
 * lease, or a job paused or cancelled meanwhile, is never overwritten.
 */
final class JobRepository
{
    public const TABLE_SUFFIX = 'fluximporter_jobs';

    /** The statuses of a job that has not ended. */
    public const UNFINISHED = ['created', 'running', 'paused'];

    /** The statuses a job ends with. */
    public const FINISHED = ['completed', 'failed', 'cancelled'];

    private const JSON = ['template', 'counters', 'warnings', 'error', 'stats'];

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Saves a new job and returns its id, 0 when the insert fails.
     *
     * @param array<string, mixed> $columns Column => value; arrays are stored as JSON.
     */
    public function insert(array $columns): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $this->wpdb->insert($this->table(), self::encode($columns + [
            // WordPress Task 31: what the job writes, so an entity's latest import is read without its template.
            'entity' => self::entityOf($columns['template'] ?? null),
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return false === $inserted ? 0 : (int) $this->wpdb->insert_id;
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $t = $this->table();
        // @phpstan-ignore argument.type
        $row = $this->wpdb->get_row((string) $this->wpdb->prepare("SELECT * FROM {$t} WHERE id = %d", $id), ARRAY_A);

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * Writes `$columns` (and `updated_at`, `version`), only while the step `$holder` holds the lease and the job's
     * status is one of `$statuses`, when given. True when the row was written.
     *
     * @param array<string, mixed> $columns
     * @param list<string>|null    $statuses
     */
    public function update(int $id, array $columns, ?string $holder = null, ?array $statuses = null): bool
    {
        [$set, $args] = self::assignments($columns);
        $where = ' WHERE id = %d';
        $args[] = $id;
        if (null !== $holder) {
            $where .= ' AND lease_holder = %s';
            $args[] = $holder;
        }
        if (null !== $statuses) {
            $where .= ' AND status IN (' . implode(', ', array_fill(0, count($statuses), '%s')) . ')';
            array_push($args, ...$statuses);
        }
        $t = $this->table();
        $query = "UPDATE {$t} SET " . implode(', ', $set) . $where;
        $sql = $this->wpdb->prepare($query, ...$args); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query((string) $sql);
    }

    /**
     * Takes the job's lease for `$holder` until `$expires` (Unix seconds), when nobody holds it or its holder's lease
     * ran out by `$now`.
     */
    public function acquireLease(int $id, string $holder, int $expires, int $now): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "UPDATE {$t} SET lease_holder = %s, lease_expires = %d WHERE id = %d"
            . ' AND (lease_holder IS NULL OR lease_expires IS NULL OR lease_expires < %d)',
            $holder,
            $expires,
            $id,
            $now,
        );

        return 1 === $this->wpdb->query((string) $sql);
    }

    /**
     * Claims the dry run for the real job `$jobId` (spec J11), when nothing claimed it first.
     */
    public function claim(int $dryRunId, int $jobId): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "UPDATE {$t} SET started_as = %d, updated_at = %s, version = version + 1 WHERE id = %d"
            . ' AND started_as IS NULL',
            $jobId,
            gmdate('Y-m-d H:i:s'),
            $dryRunId,
        );

        return 1 === $this->wpdb->query((string) $sql);
    }

    public function releaseLease(int $id, string $holder): void
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "UPDATE {$t} SET lease_holder = NULL, lease_expires = NULL WHERE id = %d AND lease_holder = %s",
            $id,
            $holder,
        );
        $this->wpdb->query((string) $sql);
    }

    /**
     * The template's newest real import that has not ended (a rollback never blocks an import, parity slice 7 R10).
     *
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function activeReal(string $templateId): ?array
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread statuses.
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE template_id = %s AND kind = 'import' AND dry_run = 0 AND status IN (%s, %s, %s)"
            . ' ORDER BY id DESC LIMIT 1',
            $templateId,
            ...self::UNFINISHED,
        );
        $row = $this->wpdb->get_row((string) $sql, ARRAY_A);

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * The schedule's finished imports, newest first: its run log (WordPress Task 27).
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function finishedOfSchedule(string $scheduleId, int $limit): array
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread statuses.
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE schedule_id = %s AND kind = 'import' AND dry_run = 0 AND origin = 'schedule'"
            . ' AND status IN (%s, %s, %s) ORDER BY id DESC LIMIT %d',
            $scheduleId,
            ...[...self::FINISHED, max(1, $limit)],
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * Real jobs (imports and rollbacks) or import dry runs, newest first, after the id `$before` (0: from the newest),
     * with the count of all of them. Dry rollbacks are the rollback dialog's own.
     *
     * @phpstan-impure
     * @return array{items: list<array<string, mixed>>, hasMore: bool, total: int}
     */
    public function page(bool $dryRun, int $before, int $limit): array
    {
        $t = $this->table();
        $flag = $dryRun ? 1 : 0;
        $kind = $dryRun ? " AND kind = 'import'" : '';
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE dry_run = %d{$kind} AND (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d",
            $flag,
            $before,
            $before,
            $limit + 1,
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);
        $rows = is_array($rows) ? array_values($rows) : [];
        $total = (int) $this->wpdb->get_var(
            // @phpstan-ignore argument.type
            (string) $this->wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE dry_run = %d{$kind}", $flag),
        );

        return [
            'items' => array_map([self::class, 'decode'], array_slice($rows, 0, $limit)),
            'hasMore' => count($rows) > $limit,
            'total' => $total,
        ];
    }

    /**
     * Dry runs last touched before `$cutoff` (a `Y-m-d H:i:s` UTC time) whose lease isn't live at `$now`.
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function idleDryRuns(string $cutoff, int $now, int $limit): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE dry_run = 1 AND updated_at < %s"
            . ' AND (lease_expires IS NULL OR lease_expires < %d) ORDER BY id ASC LIMIT %d',
            $cutoff,
            $now,
            $limit,
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * Whether a job other than `$except` still reads the staged file: a dry run (a real run may start from it), a job
     * that has not ended, or a failed one (it may be resumed).
     *
     * @phpstan-impure
     */
    public function usesStaged(string $stagedId, int $except = 0): bool
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread statuses.
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT COUNT(*) FROM {$t} WHERE staged_id = %s AND id <> %d"
            . " AND (dry_run = 1 OR status IN (%s, %s, %s, 'failed'))",
            $stagedId,
            $except,
            ...self::UNFINISHED,
        );

        return (int) $this->wpdb->get_var((string) $sql) > 0;
    }

    /**
     * Deletes the dry run when it is still idle as `idleDryRuns()` chose it: last touched before `$cutoff`, its lease
     * not live at `$now`, and not started. True when it was deleted.
     */
    public function deleteIdleDryRun(int $id, string $cutoff, int $now): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "DELETE FROM {$t} WHERE id = %d AND dry_run = 1 AND started_as IS NULL AND updated_at < %s"
            . ' AND (lease_expires IS NULL OR lease_expires < %d)',
            $id,
            $cutoff,
            $now,
        );

        return 1 === $this->wpdb->query((string) $sql);
    }

    /**
     * Marks the end of the job's run `$run` as announced (`job_finished`, spec J13): true for the one call that marks
     * it, false once that run (or a later one) is marked, so each run announces its end once.
     */
    public function announce(int $id, int $run = 0): bool
    {
        $t = $this->table();
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            // @phpstan-ignore argument.type
            $sql = (string) $this->wpdb->prepare("SELECT stats, version FROM {$t} WHERE id = %d", $id);
            $row = $this->wpdb->get_row($sql, ARRAY_A);
            if (! is_array($row)) {
                return false;
            }
            $stats = json_decode((string) $row['stats'], true);
            $stats = is_array($stats) ? $stats : [];
            $announced = $stats['announced'] ?? null;
            $last = is_int($announced) ? $announced : (true === $announced ? 0 : -1);
            if ($last >= $run) {
                return false;
            }
            $stats['announced'] = $run;
            $update = $this->wpdb->prepare(
                // @phpstan-ignore argument.type
                "UPDATE {$t} SET stats = %s, version = version + 1 WHERE id = %d AND version = %d",
                JsonValue::encode($stats),
                $id,
                (int) $row['version'],
            );
            if (1 === $this->wpdb->query((string) $update)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes `$columns` only while the job is still at `$version` (compare-and-set): true when it was.
     *
     * @param array<string, mixed> $columns
     */
    public function writeAt(int $id, int $version, array $columns): bool
    {
        [$set, $args] = self::assignments($columns);
        array_push($args, $id, $version);
        $t = $this->table();
        $query = "UPDATE {$t} SET " . implode(', ', $set) . ' WHERE id = %d AND version = %d';
        $sql = $this->wpdb->prepare($query, ...$args); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query((string) $sql);
    }

    /**
     * Finished jobs created before `$cutoff` (a `Y-m-d H:i:s` UTC time) whose lease isn't live at `$now`, rollbacks
     * first, then oldest first (retention, parity slice 7 spec R13).
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function expired(string $cutoff, int $now, int $limit): array
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread statuses.
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE status IN (%s, %s, %s) AND created_at < %s"
            . " AND (lease_expires IS NULL OR lease_expires < %d) ORDER BY kind = 'rollback' DESC, id ASC LIMIT %d",
            ...[...self::FINISHED, $cutoff, $now, max(1, $limit)],
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * The real rollbacks waiting or running, oldest first: the tick steps them on (WordPress Ruling 31).
     *
     * @phpstan-impure
     * @return list<array<string, mixed>>
     */
    public function unfinishedRollbacks(int $limit): array
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT * FROM {$t} WHERE kind = 'rollback' AND dry_run = 0 AND status IN (%s, %s)"
            . ' ORDER BY id ASC LIMIT %d',
            'created',
            'running',
            max(1, $limit),
        );
        $rows = $this->wpdb->get_results((string) $sql, ARRAY_A);

        return array_values(array_map([self::class, 'decode'], is_array($rows) ? $rows : []));
    }

    /**
     * Whether a rollback job (dry or real) other than `$except` names the import.
     *
     * @phpstan-impure
     */
    public function hasRollback(int $importId, int $except = 0): bool
    {
        $t = $this->table();
        $sql = $this->wpdb->prepare(
            // @phpstan-ignore argument.type
            "SELECT COUNT(*) FROM {$t} WHERE kind = 'rollback' AND source_ref = %s AND id <> %d",
            (string) $importId,
            $except,
        );

        return (int) $this->wpdb->get_var((string) $sql) > 0;
    }

    public function delete(int $id): void
    {
        $this->wpdb->delete($this->table(), ['id' => $id], ['%d']);
    }

    /**
     * The target entity (`post`, `user` or `term`) of a template, given as its JSON or decoded; `''` without one.
     */
    public static function entityOf(mixed $template): string
    {
        if (is_string($template)) {
            $template = json_decode($template);
        }
        if (is_array($template)) {
            $target = $template['target'] ?? null;
        } elseif (is_object($template)) {
            $target = $template->target ?? null;
        } else {
            return '';
        }
        if (is_object($target)) {
            $target = (array) $target;
        }
        $entity = is_array($target) ? ($target['entity'] ?? null) : null;

        return in_array($entity, ['post', 'user', 'term'], true) ? $entity : '';
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * The `SET` of a write of `$columns`, with `updated_at` and one more `version`, and its arguments.
     *
     * @param  array<string, mixed> $columns
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private static function assignments(array $columns): array
    {
        $set = [];
        $args = [];
        foreach (self::encode($columns + ['updated_at' => gmdate('Y-m-d H:i:s')]) as $column => $value) {
            if (null === $value) {
                $set[] = "`{$column}` = NULL";
                continue;
            }
            $set[] = "`{$column}` = " . (is_int($value) ? '%d' : '%s');
            $args[] = $value;
        }
        $set[] = '`version` = `version` + 1';

        return [$set, $args];
    }

    /**
     * @param  array<string, mixed> $columns
     * @return array<string, mixed>
     */
    private static function encode(array $columns): array
    {
        foreach ($columns as $column => $value) {
            if (in_array($column, self::JSON, true)) {
                $columns[$column] = null === $value ? null : JsonValue::encode($value);
            } elseif (is_bool($value)) {
                $columns[$column] = $value ? 1 : 0;
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $json = static function (mixed $text): mixed {
            return is_string($text) && '' !== $text ? json_decode($text, true) : null;
        };
        $int = static fn (mixed $v): ?int => null === $v || '' === $v ? null : (int) $v;
        $iso = static function (mixed $v): ?string {
            if (! is_string($v) || '' === $v || str_starts_with($v, '0000')) {
                return null;
            }
            $at = strtotime($v . ' UTC');
            return false === $at ? null : gmdate('Y-m-d\TH:i:s.000\Z', $at);
        };
        $counters = $json($row['counters'] ?? null);
        $stats = $json($row['stats'] ?? null);
        $warnings = $json($row['warnings'] ?? null);
        $error = $json($row['error'] ?? null);

        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'templateId' => (string) $row['template_id'],
            'templateRevision' => (int) $row['template_revision'],
            'template' => $row['template'],
            'origin' => (string) $row['origin'],
            'scheduleId' => '' === (string) ($row['schedule_id'] ?? '') ? null : (string) $row['schedule_id'],
            'dryRun' => 1 === (int) $row['dry_run'],
            'dryRunOf' => $int($row['dry_run_of'] ?? null),
            'startedAs' => $int($row['started_as'] ?? null),
            'publish' => 1 === (int) $row['publish'],
            'force' => 1 === (int) $row['force_run'],
            'sourceKind' => (string) $row['source_kind'],
            'sourceRef' => (string) $row['source_ref'],
            'path' => '' === (string) ($row['path'] ?? '') ? null : (string) $row['path'],
            'stagedId' => '' === (string) ($row['staged_id'] ?? '') ? null : (string) $row['staged_id'],
            'sha256' => '' === (string) ($row['sha256'] ?? '') ? null : (string) $row['sha256'],
            'converted' => 1 === (int) $row['converted'],
            'format' => (string) $row['format'],
            'status' => (string) $row['status'],
            'cursor' => ['offset' => (int) $row['cursor_offset'], 'seq' => (int) $row['cursor_seq']],
            'recordTotal' => $int($row['record_total'] ?? null),
            'counters' => JobCounters::of(is_array($counters) ? $counters : []),
            'warnings' => is_array($warnings) ? array_values(array_map('strval', $warnings)) : [],
            'error' => is_array($error) ? $error : null,
            'stats' => is_array($stats) ? $stats : [],
            'leaseHolder' => '' === (string) ($row['lease_holder'] ?? '') ? null : (string) $row['lease_holder'],
            'leaseExpires' => $int($row['lease_expires'] ?? null),
            'version' => (int) $row['version'],
            'createdBy' => (int) $row['created_by'],
            'createdAt' => $iso($row['created_at'] ?? null),
            'updatedAt' => $iso($row['updated_at'] ?? null),
            'startedAt' => $iso($row['started_at'] ?? null),
            'finishedAt' => $iso($row['finished_at'] ?? null),
        ];
    }
}
