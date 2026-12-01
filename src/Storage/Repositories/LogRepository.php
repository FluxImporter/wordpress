<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class LogRepository
{
    private const TABLE_SUFFIX = 'fluximporter_logs';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge(
            [
                'importer_id'   => '',
                'status'        => 'pending',
                'total_records' => 0,
                'total_chunks'  => 0,
                'stats'         => null,
                'started_at'    => null,
                'completed_at'  => null,
                'created_at'    => $now,
            ],
            $this->encodeStats($data),
        );
        $this->wpdb->insert($this->table(), $row);
        return (int) $this->wpdb->insert_id;
    }

    /**
     * @param int                  $id   ID of the log row to patch.
     * @param array<string, mixed> $data Partial fields to update.
     */
    public function update(int $id, array $data): bool
    {
        if (null === $this->find($id)) {
            return false;
        }
        $this->wpdb->update($this->table(), $this->encodeStats($data), ['id' => $id]);
        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $table = $this->table();
        $sql = $this->wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // @phpstan-ignore-next-line argument.type -- table name is safe prefix+constant
            "SELECT * FROM {$table} WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $id,
        );
        $row = $this->wpdb->get_row($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return is_array($row) ? $this->decodeStats($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByImporter(string $importerId): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $query = "SELECT * FROM {$table} WHERE importer_id = %s";
        // @phpstan-ignore-next-line argument.type -- table name is safe prefix+constant
        $sql = $this->wpdb->prepare($query, $importerId); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if (! is_array($rows)) {
            return [];
        }
        return array_values(array_map(fn (array $r): array => $this->decodeStats($r), $rows));
    }

    /**
     * The newest rows first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $query = "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d";
        // @phpstan-ignore-next-line argument.type -- table name is safe prefix+constant
        $sql = $this->wpdb->prepare($query, max(1, $limit)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if (! is_array($rows)) {
            return [];
        }
        return array_values(array_map(fn (array $r): array => $this->decodeStats($r), $rows));
    }

    public function delete(int $id): bool
    {
        return $this->wpdb->delete($this->table(), ['id' => $id], ['%d']) > 0;
    }

    /**
     * Merge a partial stats patch into the existing JSON blob for log row $id (recursive merge for nested arrays).
     *
     * @param array<string, mixed> $patch
     */
    // phpcs:ignore Squiz.Commenting.FunctionComment.ParamNameNoMatch -- $id is native-typed; patch carries the non-obvious shape
    public function mergeStats(int $id, array $patch): bool
    {
        $row = $this->find($id);
        if (null === $row) {
            return false;
        }
        $current = is_array($row['stats'] ?? null) ? $row['stats'] : [];
        $merged = $this->deepMerge($current, $patch);
        $this->wpdb->update(
            $this->table(),
            $this->encodeStats(['stats' => $merged]),
            ['id' => $id],
        );

        return true;
    }

    public function updateCursor(int $id, int $chunkIndex, int $resumeOffset): bool
    {
        return $this->mergeStats($id, [
            'cursor' => [
                'chunk_index'   => $chunkIndex,
                'resume_offset' => $resumeOffset,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveByImporter(string $importerId): ?array
    {
        foreach ($this->findByImporter($importerId) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (in_array($status, ['pending', 'running', 'paused'], true)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed> $base
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function deepMerge(array $base, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = $this->deepMerge($base[$key], $value);
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function encodeStats(array $data): array
    {
        if (array_key_exists('stats', $data) && null !== $data['stats'] && ! is_string($data['stats'])) {
            $data['stats'] = (string) wp_json_encode($data['stats']);
        }
        return $data;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeStats(array $row): array
    {
        if (isset($row['stats']) && is_string($row['stats']) && '' !== $row['stats']) {
            $decoded = json_decode($row['stats'], true);
            $row['stats'] = is_array($decoded) ? $decoded : $row['stats'];
        }
        return $row;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
