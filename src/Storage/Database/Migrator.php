<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

use FluxImporter\Expressions\JsonValue;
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

    /** Why the last migration attempt stopped, for the admin notice (spec S14); gone once one succeeds. */
    public const FAILURE_OPTION = 'flux_importer_migration_failure';

    /** A template name's longest, as the REST route allows (`TemplatesEndpoint::NAME_MAX`). */
    private const NAME_MAX = 100;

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

        $failure = $this->migrateImporters($wpdb);
        if (null !== $failure) {
            // Left at the old version, so the next request tries again; nothing was dropped. Said once per attempt
            // in the PHP error log, and on every admin screen until an attempt succeeds.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('Flux Importer: ' . $failure);
            update_option(self::FAILURE_OPTION, ['message' => $failure, 'at' => gmdate('c')], false);
            return;
        }

        delete_option(self::FAILURE_OPTION);
        update_option(self::OPTION_NAME, $this->currentVersion);
    }

    /**
     * Turns every importer into a template (spec S14), gives its entries their keys, moves its `removed` posts to
     * drafts, then drops the importers table. Idempotent: an importer whose template exists is not converted again,
     * and entries that have their key are left alone. Returns why it stopped when a template could not be written,
     * leaving the importers table in place; null once done.
     */
    private function migrateImporters(wpdb $wpdb): ?string
    {
        $importers = $wpdb->prefix . 'fluximporter_importers';
        if ($importers !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($importers)))) {
            return null;
        }
        $repository = new TemplateRepository($wpdb);
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $wpdb->get_results("SELECT * FROM {$importers} ORDER BY created_at ASC, id ASC", ARRAY_A);
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));

        // Converted first, so each template can name the others that write to the same target.
        $converted = [];
        $byTarget = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            $converted[$id] = ImporterMigration::convert($row);
            $byTarget[JsonValue::encode($converted[$id]['template']['target'] ?? null)][] = $row;
        }

        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            if (null === $repository->find($id)) {
                $c = $converted[$id];
                $notes = $c['notes'];
                [$name, $shortened] = $this->uniqueName($repository, $c['name'], $id);
                if ($shortened) {
                    $notes[] = self::note('name', 'name_shortened', sprintf(
                        'The importer\'s name was longer than %d characters; it was shortened',
                        self::NAME_MAX,
                    ));
                }
                $shared = self::sharedTarget($byTarget[JsonValue::encode($c['template']['target'] ?? null)], $id);
                if (null !== $shared) {
                    $notes[] = $shared;
                }
                $saved = $repository->create($name, $c['description'], $c['template'], $id, [
                    'importer'            => $id,
                    'notes'               => $notes,
                    'filterRewriteNeeded' => $c['filterRewriteNeeded'],
                    'original'            => self::original($row),
                ]);
                if (null === $saved) {
                    return sprintf(
                        'The importer "%s" (%s) could not be saved as a template: %s',
                        (string) ($row['name'] ?? ''),
                        $id,
                        '' !== $wpdb->last_error ? $wpdb->last_error : 'the database refused it',
                    );
                }
            }

            $later = [];
            $kept = $this->copyKeys(ImporterMigration::keyFields($row), $wpdb, $id);
            if ($kept > 0) {
                $later[] = self::note('key', 'composite_key_kept', sprintf(
                    '%d %s kept the old key: its parts didn\'t name the key fields in order, so the template won\'t '
                    . 'find %s, and a run creates %s again',
                    $kept,
                    1 === $kept ? 'entry' : 'entries',
                    1 === $kept ? 'it' : 'them',
                    1 === $kept ? 'it' : 'them',
                ));
            }
            $drafted = $this->draftRemovedPosts($wpdb, $id);
            if ($drafted > 0) {
                $later[] = self::note('target', 'removed_posts', sprintf(
                    '%d %s the importer had marked removed (gone from its source) %s drafts now: the removed status '
                    . 'went with reconciliation',
                    $drafted,
                    1 === $drafted ? 'post' : 'posts',
                    1 === $drafted ? 'is' : 'are',
                ));
            }
            if ([] !== $later) {
                $this->addNotes($later, $repository, $id);
            }
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name is safe prefix+constant
        $wpdb->query("DROP TABLE IF EXISTS {$importers}");

        return null;
    }

    /**
     * A free template name from the importer's, at most NAME_MAX characters with its " (2)", and whether the
     * importer's name had to be shortened.
     *
     * @return array{0: string, 1: bool}
     */
    private function uniqueName(TemplateRepository $repository, string $name, string $id): array
    {
        $name = trim($name);
        $base = '' === $name ? 'Importer ' . substr($id, 0, 8) : $name;
        $shortened = mb_strlen($base) > self::NAME_MAX;
        $fit = static fn (string $suffix): string => rtrim(mb_substr($base, 0, self::NAME_MAX - mb_strlen($suffix)))
            . $suffix;
        $candidate = $fit('');
        $n = 2;
        while (null !== $repository->findByName($candidate)) {
            $candidate = $fit(sprintf(' (%d)', $n));
            ++$n;
        }

        return [$candidate, $shortened];
    }

    /**
     * The note for an importer whose target other importers share (`$group`, its own row included), or null.
     * Templates find entries by key within a target (spec S12), where importers were kept apart by their id.
     *
     * @param  list<array<string, mixed>> $group
     * @return array{path: string, code: string, message: string}|null
     */
    private static function sharedTarget(array $group, string $id): ?array
    {
        $others = [];
        foreach ($group as $row) {
            if ($id !== (string) ($row['id'] ?? '')) {
                $others[] = sprintf('"%s" (%s)', trim((string) ($row['name'] ?? '')), (string) ($row['id'] ?? ''));
            }
        }
        if ([] === $others) {
            return null;
        }

        return self::note('target', 'shared_target', sprintf(
            'Other importers wrote to the same target: %s. Templates find entries by key within the target, not by '
            . 'importer, so when two of these templates meet the same key, the later run updates the entry and takes '
            . 'it over',
            implode(', ', $others),
        ));
    }

    /**
     * Appends notes to the template's migration notes, starting them for a template the migration didn't write.
     *
     * @param list<array{path: string, code: string, message: string}> $notes
     */
    private function addNotes(array $notes, TemplateRepository $repository, string $id): void
    {
        $row = $repository->find($id);
        if (null === $row) {
            return;
        }
        $current = is_array($row['migration_notes'] ?? null)
            ? $row['migration_notes']
            : ['importer' => $id, 'notes' => [], 'filterRewriteNeeded' => false];
        $current['notes'] = array_merge(array_values((array) ($current['notes'] ?? [])), $notes);
        $repository->update($id, (int) $row['revision'], ['migration_notes' => $current]);
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private static function note(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /**
     * Gives each entry the importer wrote a `_flux_importer_key` (spec S12) in the form the template's key computes:
     * the value of a one-field identity (`sku=A1` becomes `A1`), and the values of a composite one joined by "|" in
     * the key fields' order (`sku=A1` and `region=eu` joined by
     * "\x1f" become `A1|eu`). A composite identity whose parts don't name the
     * key fields in order keeps its old form; returns how many did.
     *
     * @param list<string> $fields
     */
    private function copyKeys(array $fields, wpdb $wpdb, string $id): int
    {
        $tables = [
            'post' => [$wpdb->postmeta, 'post_id'],
            'user' => [$wpdb->usermeta, 'user_id'],
            'term' => [$wpdb->termmeta, 'term_id'],
        ];
        $kept = 0;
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
                $key = self::key($fields, $identity);
                if (null === $key) {
                    $key = $identity;
                    ++$kept;
                }
                add_metadata($type, (int) $entry['object_id'], self::META_KEY, wp_slash($key), true);
            }
        }

        return $kept;
    }

    /**
     * The template form of an old identity, or null for a composite one whose parts don't name `$fields` in order.
     *
     * @param list<string> $fields
     */
    private static function key(array $fields, string $identity): ?string
    {
        if (! str_contains($identity, "\x1f")) {
            return (string) preg_replace('/^[^=]*=/', '', $identity, 1);
        }
        $parts = explode("\x1f", $identity);
        if (count($parts) !== count($fields)) {
            return null;
        }
        $values = [];
        foreach ($parts as $i => $part) {
            $prefix = $fields[$i] . '=';
            if (! str_starts_with($part, $prefix)) {
                return null;
            }
            $values[] = substr($part, strlen($prefix));
        }

        return implode('|', $values);
    }

    /**
     * Moves the importer's posts in the retired `removed` status to `draft`, keeping their key and owner; WordPress
     * no longer registers the status, so they would drop out of every list and the next run would duplicate them.
     * Returns how many moved.
     */
    private function draftRemovedPosts(wpdb $wpdb, string $id): int
    {
        $ids = $wpdb->get_col($wpdb->prepare(
            // @phpstan-ignore-next-line argument.type -- the core posts table name
            "SELECT p.ID FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = %s
             WHERE p.post_status = %s",
            self::META_OWNER,
            $id,
            'removed',
        ));
        $moved = 0;
        foreach ($ids as $post) {
            if (false !== $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => (int) $post])) {
                clean_post_cache((int) $post);
                ++$moved;
            }
        }

        return $moved;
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
