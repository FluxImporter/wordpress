<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class ImporterRepository
{
    private const TABLE_SUFFIX = 'fluximporter_importers';

    /** @var list<string> Columns stored as JSON longtext. */
    private const JSON_COLUMNS = ['source_config', 'field_mapping', 'settings'];

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $data Requires at least `id` (UUID) and `name`.
     */
    public function create(array $data): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = array_merge(
            [
                'id'            => '',
                'name'          => '',
                'description'   => '',
                'source_type'   => '',
                'source_config' => null,
                'field_mapping' => null,
                'entity_type'   => 'post',
                'post_type'     => 'post',
                'unique_field'  => null,
                'status'        => 'draft',
                'settings'      => null,
                'created_at'    => $now,
                'updated_at'    => $now,
            ],
            $this->encodeJson($data),
        );
        $this->wpdb->insert($this->table(), $row);
        return (string) $row['id'];
    }

    /**
     * @param string               $id   UUID of the importer to patch.
     * @param array<string, mixed> $data Partial fields to update. `updated_at` is always set.
     */
    public function update(string $id, array $data): bool
    {
        if (null === $this->find($id)) {
            return false;
        }
        $patch = $this->encodeJson($data);
        $patch['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->wpdb->update($this->table(), $patch, ['id' => $id]);
        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $table = $this->table();
        $sql = $this->wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // @phpstan-ignore-next-line argument.type -- table name is safe prefix+constant
            "SELECT * FROM {$table} WHERE id = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $id,
        );
        $row = $this->wpdb->get_row($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return is_array($row) ? $this->decodeJson($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $this->wpdb->get_results("SELECT * FROM {$table}", ARRAY_A);
        if (! is_array($rows)) {
            return [];
        }
        return array_values(array_map(fn (array $r): array => $this->decodeJson($r), $rows));
    }

    public function delete(string $id): bool
    {
        $affected = $this->wpdb->delete($this->table(), ['id' => $id], ['%s']);
        return $affected > 0;
    }

    /**
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function encodeJson(array $data): array
    {
        foreach (self::JSON_COLUMNS as $col) {
            if (array_key_exists($col, $data) && null !== $data[$col] && ! is_string($data[$col])) {
                $data[$col] = (string) wp_json_encode($data[$col]);
            }
        }
        return $data;
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeJson(array $row): array
    {
        foreach (self::JSON_COLUMNS as $col) {
            if (array_key_exists($col, $row) && is_string($row[$col]) && '' !== $row[$col]) {
                $decoded = json_decode($row[$col], true);
                $row[$col] = is_array($decoded) ? $decoded : $row[$col];
            }
        }
        return $row;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
