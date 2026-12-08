<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use FluxImporter\Core\Uuid;
use FluxImporter\Sources\Provider\LastFetch;
use wpdb;

/**
 * Saved sources (`fluximporter_sources`, spec U1): EmDash's `SourceRow` (`plugin/sources.ts:36-76`) with the
 * WordPress additions `delimiter` (P13) and the state of a fetch between steps (U15).
 *
 * A row reads as `{id, name, kind, url, credential, config, delimiter, lastFetch, lastError, fetchState, pinnedKeys,
 * revision, createdAt, updatedAt}`: `lastFetch` a `LastFetch` or null, `config`, `lastError` and `fetchState` arrays or
 * null, `pinnedKeys` the sorted config keys a fetch pinned (EmDash `SourceRow.pinnedKeys`; `[]` when none). Every write
 * after the insert compares `revision`.
 */
final class SourceRepository
{
    public const TABLE_SUFFIX = 'fluximporter_sources';

    public const NAME_MAX = 100;

    /** The columns `update()` writes as JSON, by patch key. */
    private const JSON = [
        'config'     => 'config',
        'lastError'  => 'last_error',
        'fetchState' => 'fetch_state',
        'pinnedKeys' => 'pinned_keys',
    ];

    /** The columns `update()` writes as text, by patch key. */
    private const TEXT = ['name' => 'name', 'url' => 'url', 'credential' => 'credential', 'delimiter' => 'delimiter'];

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Saves a new source and returns its row; null when the name is taken or the insert fails.
     *
     * @param  array{name: string, kind?: string, url?: string, credential?: string, config?: array<string, mixed>,
     *               delimiter?: string} $fields
     * @return array<string, mixed>|null
     */
    public function create(array $fields): ?array
    {
        if (null !== $this->findByName($fields['name'])) {
            return null;
        }
        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $this->wpdb->insert($this->table(), [
            'id'          => $id,
            'name'        => $fields['name'],
            'kind'        => $fields['kind'] ?? 'url',
            'url'         => $fields['url'] ?? null,
            'credential'  => $fields['credential'] ?? null,
            'config'      => isset($fields['config']) ? (string) wp_json_encode($fields['config']) : null,
            'delimiter'   => $fields['delimiter'] ?? null,
            'last_fetch'  => null,
            'last_error'  => null,
            'staged_id'   => null,
            'fetch_state' => null,
            'revision'    => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return false === $inserted ? null : $this->find($id);
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $this->wpdb->prepare("SELECT * FROM {$table} WHERE id = %s", $id); // @phpstan-ignore argument.type
        $row = $this->wpdb->get_row($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * The row named exactly `$name`.
     *
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $this->wpdb->prepare("SELECT * FROM {$table} WHERE name = %s", $name); // @phpstan-ignore argument.type
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        foreach (is_array($rows) ? $rows : [] as $row) {
            // The column's collation ignores case; names are unique as written.
            if (is_array($row) && $name === (string) ($row['name'] ?? '')) {
                return self::decode($row);
            }
        }

        return null;
    }

    /**
     * Every source, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $this->wpdb->get_results("SELECT * FROM {$table} ORDER BY created_at DESC, id ASC", ARRAY_A);

        return array_values(array_map(
            static fn (array $row): array => self::decode($row),
            array_filter(is_array($rows) ? $rows : [], 'is_array'),
        ));
    }

    /**
     * Compare-and-set: applies `$patch` (`name`, `url`, `credential`, `config`, `delimiter`, `lastFetch`,
     * `lastError`, `fetchState`, `pinnedKeys`; null clears, and so does `[]` for `pinnedKeys`) when the stored revision
     * is `$revision`, and returns the row with the next revision; null when the row is gone or another write got there
     * first.
     *
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public function update(string $id, int $revision, array $patch): ?array
    {
        $set = [];
        foreach (self::TEXT as $key => $column) {
            if (array_key_exists($key, $patch)) {
                $set[$column] = null === $patch[$key] ? null : (string) $patch[$key];
            }
        }
        if ([] === ($patch['pinnedKeys'] ?? null)) {
            $patch['pinnedKeys'] = null;
        }
        foreach (self::JSON as $key => $column) {
            if (array_key_exists($key, $patch)) {
                $set[$column] = null === $patch[$key] ? null : (string) wp_json_encode($patch[$key]);
            }
        }
        if (array_key_exists('lastFetch', $patch)) {
            $fetch = $patch['lastFetch'];
            $set['last_fetch'] = $fetch instanceof LastFetch ? (string) wp_json_encode($fetch->toArray()) : null;
            $set['staged_id'] = $fetch instanceof LastFetch ? $fetch->stagedId : null;
        }
        $set['revision'] = $revision + 1;
        $set['updated_at'] = gmdate('Y-m-d H:i:s');
        $updated = $this->wpdb->update($this->table(), $set, ['id' => $id, 'revision' => $revision]);

        return 1 === $updated ? $this->find($id) : null;
    }

    public function delete(string $id, int $revision): bool
    {
        return 1 === $this->wpdb->delete($this->table(), ['id' => $id, 'revision' => $revision], ['%s', '%d']);
    }

    /**
     * Whether a source's last fetch names the staged file, or a job still reads it: a dry run (its real run may
     * start from it) or a job that has not ended (parity slice 6, spec J12).
     */
    public function usesStaged(string $id): bool
    {
        $t = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sql = $this->wpdb->prepare("SELECT id FROM {$t} WHERE staged_id = %s", $id); // @phpstan-ignore argument.type
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if (is_array($rows) && [] !== $rows) {
            return true;
        }

        return (new \FluxImporter\Jobs\JobRepository($this->wpdb))->usesStaged($id);
    }

    /**
     * @param  array<mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $json = static function (mixed $text): ?array {
            $value = is_string($text) && '' !== $text ? json_decode($text, true) : null;
            return is_array($value) ? $value : null;
        };
        $text = static fn (mixed $v): ?string => is_string($v) && '' !== $v ? $v : null;

        return [
            'id'         => (string) ($row['id'] ?? ''),
            'name'       => (string) ($row['name'] ?? ''),
            'kind'       => (string) ($row['kind'] ?? 'url'),
            'url'        => $text($row['url'] ?? null),
            'credential' => $text($row['credential'] ?? null),
            'config'     => $json($row['config'] ?? null),
            'delimiter'  => $text($row['delimiter'] ?? null),
            'lastFetch'  => LastFetch::fromArray($json($row['last_fetch'] ?? null)),
            'lastError'  => $json($row['last_error'] ?? null),
            'fetchState' => $json($row['fetch_state'] ?? null),
            'pinnedKeys' => self::keys($json($row['pinned_keys'] ?? null)),
            'revision'   => (int) ($row['revision'] ?? 1),
            'createdAt'  => (string) ($row['created_at'] ?? ''),
            'updatedAt'  => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * @param  array<mixed>|null $value
     * @return list<string>
     */
    private static function keys(?array $value): array
    {
        return array_values(array_filter($value ?? [], 'is_string'));
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
