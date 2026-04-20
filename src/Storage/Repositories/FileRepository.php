<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use wpdb;

final class FileRepository
{
    private const TABLE_SUFFIX = 'fluximporter_files';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * @param array{name:string,filename:string,path:string,type:string,size:int,uploaded_at?:string} $data
     */
    public function create(array $data): int
    {
        $data['uploaded_at'] = $data['uploaded_at'] ?? gmdate('Y-m-d H:i:s');
        $this->wpdb->insert(
            $this->table(),
            $data,
            ['%s', '%s', '%s', '%s', '%d', '%s'],
        );
        return (int) $this->wpdb->insert_id;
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
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $table = $this->table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $this->wpdb->get_results("SELECT * FROM {$table}", ARRAY_A);
        return is_array($rows) ? array_values($rows) : [];
    }

    public function delete(int $id): bool
    {
        $affected = $this->wpdb->delete($this->table(), ['id' => $id], ['%d']);
        return $affected > 0;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
