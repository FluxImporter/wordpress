<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Repositories;

use FluxImporter\Core\Uuid;
use FluxImporter\Expressions\JsonValue;
use wpdb;

/**
 * Saved templates (`fluximporter_templates`, spec S14): a name, a description, the template as JSON in
 * `JsonValue::decodeTemplate` form (so `{}`, `{"0": …}` and `[]` survive), a revision for compare-and-set updates,
 * and the migration notes of a template made from an importer.
 *
 * A row is `{id, name, description, template, revision, migration_notes, created_at, updated_at}`, with `template`
 * decoded and `migration_notes` decoded or null.
 */
final class TemplateRepository
{
    public const TABLE_SUFFIX = 'fluximporter_templates';

    /** A template name's longest, in characters, wherever it comes from (REST, the CLI, the migration). */
    public const NAME_MAX = 100;

    /**
     * `$name`, or `$name (n)` for `$n` above 1, cut to fit NAME_MAX characters with its number.
     */
    public static function fitName(string $name, int $n = 1): string
    {
        $suffix = $n > 1 ? sprintf(' (%d)', $n) : '';

        return rtrim(mb_substr($name, 0, self::NAME_MAX - mb_strlen($suffix))) . $suffix;
    }

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    /**
     * Saves a new template and returns its row; null when the name or id is taken.
     *
     * @param  array<string, mixed>|null $notes
     * @return array<string, mixed>|null
     */
    public function create(
        string $name,
        string $description,
        mixed $template,
        ?string $id = null,
        ?array $notes = null
    ): ?array {
        if (null !== $this->findByName($name)) {
            return null;
        }
        $id ??= Uuid::v4();
        if (null !== $this->find($id)) {
            return null;
        }
        $now = gmdate('Y-m-d H:i:s');
        $inserted = $this->wpdb->insert($this->table(), [
            'id'              => $id,
            'name'            => $name,
            'description'     => $description,
            'template'        => JsonValue::encode($template),
            'revision'        => 1,
            'migration_notes' => null === $notes ? null : JsonValue::encode($notes),
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return false === $inserted ? null : $this->find($id);
    }

    /**
     * The row, read from the database each call.
     *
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
     * The row named exactly `$name`, read from the database each call.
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
     * Every template, newest first.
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
     * Compare-and-set: applies `$patch` (`name`, `description`, `template`, `migration_notes`) when the stored
     * revision is `$revision`, and returns the row with the next revision; null when the row is gone or another
     * write got there first.
     *
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    public function update(string $id, int $revision, array $patch): ?array
    {
        $set = [];
        foreach (['name', 'description'] as $column) {
            if (array_key_exists($column, $patch)) {
                $set[$column] = (string) $patch[$column];
            }
        }
        if (array_key_exists('template', $patch)) {
            $set['template'] = JsonValue::encode($patch['template']);
        }
        if (array_key_exists('migration_notes', $patch)) {
            $set['migration_notes'] = null === $patch['migration_notes']
                ? null
                : JsonValue::encode($patch['migration_notes']);
        }
        $set['revision'] = $revision + 1;
        $set['updated_at'] = gmdate('Y-m-d H:i:s');
        $updated = $this->wpdb->update($this->table(), $set, ['id' => $id, 'revision' => $revision]);

        return 1 === $updated ? $this->find($id) : null;
    }

    /**
     * Deletes the template when the stored revision is `$revision`.
     */
    public function delete(string $id, int $revision): bool
    {
        return 1 === $this->wpdb->delete($this->table(), ['id' => $id, 'revision' => $revision], ['%s', '%d']);
    }

    /**
     * @param  array<mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $notes = $row['migration_notes'] ?? null;

        return [
            'id'              => (string) ($row['id'] ?? ''),
            'name'            => (string) ($row['name'] ?? ''),
            'description'     => (string) ($row['description'] ?? ''),
            'template'        => JsonValue::decodeTemplate((string) ($row['template'] ?? '{}')),
            'revision'        => (int) ($row['revision'] ?? 1),
            'migration_notes' => is_string($notes) && '' !== $notes ? json_decode($notes, true) : null,
            'created_at'      => (string) ($row['created_at'] ?? ''),
            'updated_at'      => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function table(): string
    {
        return $this->wpdb->prefix . self::TABLE_SUFFIX;
    }
}
