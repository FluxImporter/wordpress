<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

use FluxImporter\Storage\Repositories\TemplateRepository;
use wpdb;

// A migration reads and rewrites the plugin's own tables once: there is nothing to cache, and no API for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

final class Migrator
{
    public const OPTION_NAME = 'flux_importer_db_version';

    /** The version that turns importers into templates (spec S14). */
    public const TEMPLATES_VERSION = 6;

    /** Where the key of an entry lives (spec S12); the owner stays in `_flux_importer_id`. */
    public const META_KEY = '_flux_importer_key';

    public const META_OWNER = '_flux_importer_id';

    private const META_UNIQUE_VALUE = '_flux_unique_value';

    public function __construct(private readonly int $currentVersion)
    {
    }

    public function run(): void
    {
        $stored = (int) get_option(self::OPTION_NAME, 0);
        if ($stored >= $this->currentVersion) {
            return;
        }

        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        /** @var wpdb $wpdb */
        global $wpdb;
        $prefix = $wpdb->prefix;
        $charsetCollate = $wpdb->get_charset_collate();

        $templates = "CREATE TABLE {$prefix}fluximporter_templates (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            description text,
            template longtext NOT NULL,
            revision int NOT NULL DEFAULT 1,
            migration_notes longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_name (name(191))
        ) {$charsetCollate};";

        $logs = "CREATE TABLE {$prefix}fluximporter_logs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            importer_id varchar(36) NOT NULL,
            status varchar(20) DEFAULT 'pending',
            total_records int DEFAULT 0,
            total_chunks int DEFAULT 0,
            stats longtext,
            started_at datetime,
            completed_at datetime,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_importer (importer_id),
            KEY idx_status (status)
        ) {$charsetCollate};";

        $files = "CREATE TABLE {$prefix}fluximporter_files (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            filename varchar(255) NOT NULL,
            path text NOT NULL,
            type varchar(100) NOT NULL,
            size bigint(20) NOT NULL,
            uploaded_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_uploaded (uploaded_at)
        ) {$charsetCollate};";

        dbDelta([$templates, $logs, $files]);

        if (! $this->migrateImporters($wpdb)) {
            // Left at the old version, so the next request tries again; nothing was dropped.
            return;
        }

        update_option(self::OPTION_NAME, $this->currentVersion);
    }

    /**
     * Turns every importer into a template (spec S14), copies its entries' keys, then drops the importers table.
     * Idempotent: an importer whose template exists is not converted again. Returns false when a template could not
     * be written, leaving the importers table in place.
     */
    private function migrateImporters(wpdb $wpdb): bool
    {
        $importers = $wpdb->prefix . 'fluximporter_importers';
        if ($importers !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($importers)))) {
            return true;
        }
        $repository = new TemplateRepository($wpdb);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $wpdb->get_results("SELECT * FROM {$importers} ORDER BY created_at ASC, id ASC", ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if (null === $repository->find($id)) {
                $converted = ImporterMigration::convert($row);
                $saved = $repository->create(
                    $this->uniqueName($repository, $converted['name'], $id),
                    $converted['description'],
                    $converted['template'],
                    $id,
                    [
                        'importer'            => $id,
                        'notes'               => $converted['notes'],
                        'filterRewriteNeeded' => $converted['filterRewriteNeeded'],
                        'original'            => self::original($row),
                    ],
                );
                if (null === $saved) {
                    return false;
                }
            }
            $this->copyKeys($wpdb, $id);
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name is safe prefix+constant
        $wpdb->query("DROP TABLE IF EXISTS {$importers}");

        return true;
    }

    private function uniqueName(TemplateRepository $repository, string $name, string $id): string
    {
        $name = trim($name);
        $base = '' === $name ? 'Importer ' . substr($id, 0, 8) : $name;
        $candidate = $base;
        $n = 2;
        while (null !== $repository->findByName($candidate)) {
            $candidate = sprintf('%s (%d)', $base, $n);
            ++$n;
        }

        return $candidate;
    }

    /**
     * Gives each entry the importer wrote a `_flux_importer_key` (spec S12): the value of a one-field identity
     * (`sku=A1` becomes `A1`), or the old composite identity as it was.
     */
    private function copyKeys(wpdb $wpdb, string $id): void
    {
        $tables = [
            'post' => [$wpdb->postmeta, 'post_id'],
            'user' => [$wpdb->usermeta, 'user_id'],
            'term' => [$wpdb->termmeta, 'term_id'],
        ];
        foreach ($tables as $type => [$table, $column]) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core meta table and column names
            $sql = $wpdb->prepare(
                // @phpstan-ignore-next-line argument.type -- core meta table and column names
                "SELECT o.{$column} AS object_id, u.meta_value AS identity FROM {$table} o
                 JOIN {$table} u ON u.{$column} = o.{$column} AND u.meta_key = %s
                 LEFT JOIN {$table} k ON k.{$column} = o.{$column} AND k.meta_key = %s
                 WHERE o.meta_key = %s AND o.meta_value = %s AND k.{$column} IS NULL",
                self::META_UNIQUE_VALUE,
                self::META_KEY,
                self::META_OWNER,
                $id,
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $entries = $wpdb->get_results((string) $sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            foreach (is_array($entries) ? $entries : [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $identity = (string) ($entry['identity'] ?? '');
                $key = str_contains($identity, "\x1f")
                    ? $identity
                    : (string) preg_replace('/^[^=]*=/', '', $identity, 1);
                add_metadata($type, (int) $entry['object_id'], self::META_KEY, $key, true);
            }
        }
    }

    /**
     * The importer row as the notes keep it, its JSON columns decoded.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function original(array $row): array
    {
        foreach (['source_config', 'field_mapping', 'settings'] as $column) {
            if (is_string($row[$column] ?? null)) {
                $decoded = json_decode($row[$column], true);
                $row[$column] = is_array($decoded) ? $decoded : $row[$column];
            }
        }

        return $row;
    }
}
