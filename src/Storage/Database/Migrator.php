<?php

declare(strict_types=1);

namespace FluxImporter\Storage\Database;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\Repositories\TemplateRepository;
use wpdb;

// A migration reads and rewrites the plugin's own tables once: there is nothing to cache, and no API for them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

final class Migrator
{
    public const OPTION_NAME = 'flux_importer_db_version';

    /**
     * Every table `run()` creates, without the site's prefix. A migration that adds a table adds it here, so uninstall
     * and a deleted site of a network drop it (WordPress Task 32); a real-WordPress test checks the list.
     */
    public const TABLES = [
        'fluximporter_templates',
        'fluximporter_files',
        'fluximporter_sources',
        'fluximporter_schedules',
        'fluximporter_jobs',
        'fluximporter_records',
        'fluximporter_journal',
        'fluximporter_notifications',
    ];

    /** Tables of older versions that `run()` converts and drops, left on a site that never upgraded. */
    public const LEGACY_TABLES = ['fluximporter_importers', 'fluximporter_logs'];

    /** The version that turns importers into templates (spec S14). */
    public const TEMPLATES_VERSION = 6;

    /** The version that adds `fluximporter_sources` (parity slice 3). */
    public const SOURCES_VERSION = 7;

    /** The version that adds `fluximporter_schedules` (parity slice 4). */
    public const SCHEDULES_VERSION = 8;

    /** The version that adds `needs_remap` to `fluximporter_templates` (parity slice 5). */
    public const TEMPLATE_REMAP_VERSION = 9;

    /** The version that adds `fluximporter_jobs` and `fluximporter_records` and drops `fluximporter_logs` (slice 6). */
    public const JOBS_VERSION = 10;

    /** Version 11 (fix round 2): a record row keeps where its create began (`write_after`). */
    public const RECORD_WRITE_AFTER_VERSION = 11;

    /** Version 12 (parity slice 7): the run journal, `fluximporter_journal` (spec R1). */
    public const JOURNAL_VERSION = 12;

    /**
     * Version 13 (parity slice 8): a schedule's `missing` setting, and the records' `(job_id, source_key)` key the
     * missing phase looks keys up by.
     */
    public const SCHEDULE_MISSING_VERSION = 13;

    /**
     * Version 14 (parity slice 8 fix round 1): the records' `(job_id, entity_id)` key, by which the missing phase asks
     * whether a first-pass record reached a post.
     */
    public const RECORDS_ENTITY_VERSION = 14;

    /** Version 15 (WordPress Task 26): a schedule's `minRecords` setting, `min_records` (null when none is set). */
    public const SCHEDULE_MIN_RECORDS_VERSION = 15;

    /**
     * Version 16 (WordPress Task 27): a schedule's `notify` setting, and `fluximporter_notifications`, one row per
     * email sent about a scheduled run or a launch.
     */
    public const NOTIFICATIONS_VERSION = 16;

    /**
     * Version 17 (WordPress Task 29): a schedule's push trigger, the SHA-256 of its token (`trigger_token_hash`) and
     * when its last trigger was accepted (`last_trigger_at`).
     */
    public const TRIGGER_VERSION = 17;

    /**
     * Version 18 (WordPress Task 31): a job's target entity (`entity`, filled from the templates of the jobs before
     * it), and the records' `(entity_id, updated_at)` key, by which the meta box and the list column ask for an
     * entity's latest import.
     */
    public const ENTITY_INFO_VERSION = 18;

    /**
     * Version 19 (WordPress Task 22): the config keys a source's fetch pinned (`pinned_keys`), such as an SFTP host
     * key, which a schedule's source pin leaves out.
     */
    public const SOURCE_PINS_VERSION = 19;

    /**
     * Version 20 (WordPress.org review, round 1): the AI provider, key and model a site saved before the AI went
     * through WordPress's AI Client are removed from the settings option (`SettingsSchema::RETIRED`).
     */
    public const RETIRED_AI_KEYS_VERSION = 20;

    /**
     * Version 21 (parity slice 15): child records. A record row names a child's map and parent key (`child_map`,
     * `parent_key`) and a parent's maps read (`children`); a journal row names a child's map and parent key, and the
     * journal is read by `seq` (`job_seq`), so a rollback undoes a cascade's parent before its children.
     */
    public const CHILD_RECORDS_VERSION = 21;

    /** Jobs read per query while version 18 fills `entity` from their templates. */
    private const ENTITY_FILL_BATCH = 100;

    /** Where the key of an entry lives (spec S12); the owner stays in `_flux_importer_id`. */
    public const META_KEY = '_flux_importer_key';

    public const META_OWNER = '_flux_importer_id';

    /** Why the last migration attempt stopped, for the admin notice (spec S14); gone once one succeeds. */
    public const FAILURE_OPTION = 'flux_importer_migration_failure';

    /** The options row a running migration holds (`OptionLock`), so another request skips it rather than run it too. */
    public const LOCK = 'flux_importer_migration_lock';

    /**
     * How long a migration whose request died (a fatal error, or the time limit) keeps the lock. Until then the other
     * requests skip the migration and run on the tables as they are, as on a request that lost the race; the first
     * request after it tries again.
     */
    private const LOCK_SECONDS = 300;

    /** How long a failure already logged and recorded stays quiet while every request tries again. */
    private const FAILURE_QUIET_SECONDS = 3600;

    private const META_UNIQUE_VALUE = '_flux_unique_value';

    public function __construct(private readonly int $currentVersion)
    {
    }

    public function run(): void
    {
        if ((int) get_option(self::OPTION_NAME, 0) >= $this->currentVersion) {
            return;
        }
        /** @var wpdb $wpdb */
        global $wpdb;
        // One request migrates at a time: another that finds it running skips the migration and leaves it to the next
        // request, rather than waiting or running it twice (network activation, a new site and the site's own first
        // request can meet).
        $lock = new OptionLock($wpdb, null, self::LOCK_SECONDS);
        $token = $lock->acquire(self::LOCK);
        if (null === $token) {
            return;
        }
        try {
            // Read again past the options cache: the request that held the lock may have just finished.
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete(self::OPTION_NAME, 'options');
            $stored = (int) get_option(self::OPTION_NAME, 0);
            if ($stored < $this->currentVersion) {
                $this->migrate($stored);
            }
        } finally {
            $lock->release(self::LOCK, $token);
        }
    }

    /**
     * Brings the site's tables from version `$stored` to the current one.
     */
    private function migrate(int $stored): void
    {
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
            needs_remap tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_name (name(191))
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

        // Version 7 (parity slice 3): saved sources, with the fetch a source is in the middle of. Version 19 (Task 22):
        // the config keys a fetch pinned.
        $sources = "CREATE TABLE {$prefix}fluximporter_sources (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            kind varchar(64) NOT NULL DEFAULT 'url',
            url text,
            credential varchar(64),
            config longtext,
            delimiter varchar(8),
            last_fetch longtext,
            last_error longtext,
            staged_id varchar(32),
            fetch_state longtext,
            pinned_keys text,
            revision int NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY idx_name (name(191)),
            KEY idx_staged (staged_id)
        ) {$charsetCollate};";

        // Version 8 (parity slice 4): schedules. `revision` is the route revision, `version` what every write compares.
        $schedules = "CREATE TABLE {$prefix}fluximporter_schedules (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            template_id varchar(36) NOT NULL,
            template_revision int NOT NULL,
            source_id varchar(36) NOT NULL,
            source_pin char(64) NOT NULL,
            cron varchar(1024) NOT NULL,
            publish tinyint(1) NOT NULL DEFAULT 1,
            enabled tinyint(1) NOT NULL DEFAULT 1,
            pause longtext,
            due longtext,
            launch longtext,
            last_launch longtext,
            last_import longtext,
            missing longtext,
            min_records int unsigned,
            notify longtext,
            trigger_token_hash char(64),
            last_trigger_at datetime,
            launch_failures int NOT NULL DEFAULT 0,
            armed_by bigint(20) unsigned NOT NULL DEFAULT 0,
            next_run_at datetime,
            revision int NOT NULL DEFAULT 1,
            version int NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY idx_name (name(191)),
            KEY idx_template (template_id),
            KEY idx_source (source_id)
        ) {$charsetCollate};";

        // Version 10 (parity slice 6): jobs and their record rows, replacing slice 1's logs (spec J1, J2).
        $jobs = "CREATE TABLE {$prefix}fluximporter_jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(16) NOT NULL DEFAULT 'import',
            template_id varchar(36) NOT NULL,
            template_revision int NOT NULL DEFAULT 0,
            template longtext NOT NULL,
            origin varchar(16) NOT NULL DEFAULT 'api',
            schedule_id varchar(36),
            dry_run tinyint(1) NOT NULL DEFAULT 0,
            dry_run_of bigint(20) unsigned,
            started_as bigint(20) unsigned,
            publish tinyint(1) NOT NULL DEFAULT 1,
            force_run tinyint(1) NOT NULL DEFAULT 0,
            entity varchar(16) NOT NULL DEFAULT '',
            source_kind varchar(16) NOT NULL,
            source_ref varchar(255) NOT NULL DEFAULT '',
            path text,
            staged_id varchar(32),
            sha256 char(64),
            converted tinyint(1) NOT NULL DEFAULT 0,
            format varchar(16) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'created',
            cursor_offset bigint(20) unsigned NOT NULL DEFAULT 0,
            cursor_seq bigint(20) unsigned NOT NULL DEFAULT 0,
            record_total bigint(20) unsigned,
            counters longtext,
            warnings longtext,
            error longtext,
            stats longtext,
            lease_holder varchar(32),
            lease_expires bigint(20),
            version int NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            started_at datetime,
            finished_at datetime,
            PRIMARY KEY  (id),
            KEY idx_template_status (template_id, status),
            KEY idx_dry_run (dry_run, updated_at),
            KEY idx_staged (staged_id)
        ) {$charsetCollate};";

        $records = "CREATE TABLE {$prefix}fluximporter_records (
            job_id bigint(20) unsigned NOT NULL,
            seq bigint(20) unsigned NOT NULL,
            status varchar(16) NOT NULL,
            source_key varchar(1024),
            entity_id bigint(20) unsigned,
            action varchar(16),
            changes longtext,
            errors longtext,
            warnings longtext,
            write_after bigint(20) unsigned,
            child_map varchar(64),
            parent_key varchar(1024),
            children text,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (job_id,seq),
            KEY idx_job_status (job_id, status),
            KEY idx_job_key (job_id, source_key(191)),
            KEY idx_job_entity (job_id, entity_id),
            KEY idx_entity (entity_id, updated_at)
        ) {$charsetCollate};";

        // Version 12 (parity slice 7): what each real import's first write to an entity found there (spec R1).
        $journal = "CREATE TABLE {$prefix}fluximporter_journal (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id bigint(20) unsigned NOT NULL,
            seq bigint(20) unsigned NOT NULL,
            row_key char(32) NOT NULL,
            kind varchar(16) NOT NULL,
            entity varchar(16) NOT NULL,
            object_id bigint(20) unsigned,
            source_key varchar(1024),
            scope longtext,
            prior longtext,
            written longtext,
            child_map varchar(64),
            parent_key varchar(1024),
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY job_row (job_id,row_key),
            KEY job_id (job_id,id),
            KEY job_seq (job_id,seq,id),
            KEY entity_object (entity,object_id)
        ) {$charsetCollate};";

        // Version 16 (WordPress Task 27): each email to each recipient, about a run (its job) or a launch (none).
        $notifications = "CREATE TABLE {$prefix}fluximporter_notifications (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id bigint(20) unsigned,
            schedule_id varchar(36) NOT NULL,
            kind varchar(32) NOT NULL,
            recipient varchar(254) NOT NULL,
            sent_at datetime NOT NULL,
            ok tinyint(1) NOT NULL DEFAULT 0,
            error text,
            PRIMARY KEY  (id),
            KEY idx_job (job_id, id),
            KEY idx_schedule (schedule_id, job_id, sent_at)
        ) {$charsetCollate};";

        if (! function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        dbDelta([$templates, $files, $sources, $schedules, $jobs, $records, $journal, $notifications]);
        if ($stored >= self::SCHEDULES_VERSION && $stored < self::JOBS_VERSION) {
            $this->forgetLogIds($wpdb);
        }
        if ($stored >= self::JOBS_VERSION && $stored < self::ENTITY_INFO_VERSION) {
            $this->fillJobEntities($wpdb);
        }
        if ($stored < self::RETIRED_AI_KEYS_VERSION) {
            (new SettingsStore(new SettingsSchema()))->forgetRetired();
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table
        $wpdb->query("DROP TABLE IF EXISTS {$prefix}fluximporter_logs");

        $failure = $this->migrateImporters($wpdb);
        if (null !== $failure) {
            // Left at the old version, so the next request tries again; the importers table stays. Shown on every admin
            // screen until an attempt succeeds; logged and recorded when the reason changes, and at most once an
            // hour while it stays the same, so a failure doesn't write on every request.
            $last = get_option(self::FAILURE_OPTION);
            $quiet = is_array($last) && $failure === ($last['message'] ?? null)
                && time() - (int) strtotime((string) ($last['at'] ?? '')) < self::FAILURE_QUIET_SECONDS;
            if (! $quiet) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log('Flux Importer: ' . $failure);
                update_option(self::FAILURE_OPTION, ['message' => $failure, 'at' => gmdate('c')], false);
            }
            return;
        }

        delete_option(self::FAILURE_OPTION);
        update_option(self::OPTION_NAME, $this->currentVersion);
    }

    /**
     * Drops every table of the site whose table prefix is `$prefix`, the legacy ones included. The current site's by
     * default.
     */
    public static function dropTables(?string $prefix = null): void
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $prefix ??= $wpdb->prefix;
        foreach ([...self::TABLES, ...self::LEGACY_TABLES] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own tables
            $wpdb->query("DROP TABLE IF EXISTS `{$prefix}{$table}`");
        }
    }

    /**
     * Version 10: a schedule's launch, last launch and last import named slice 1's job logs by id, and the new jobs
     * table counts its ids from 1 again, so such an id could name another job. The launch in flight is dropped (no
     * job continues a log) with the last import it recorded, so the same file imports again; otherwise the last launch
     * and the last import forget the id and keep the rest.
     */
    private function forgetLogIds(wpdb $wpdb): void
    {
        $table = $wpdb->prefix . 'fluximporter_schedules';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe prefix+constant
        $rows = $wpdb->get_results("SELECT id, launch, last_launch, last_import FROM {$table}", ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $patch = [];
            $launch = json_decode((string) ($row['launch'] ?? ''), true);
            $columns = ['last_launch', 'last_import'];
            if (is_array($launch) && isset($launch['jobId'])) {
                // The import in flight is abandoned: its file must import again, not read as done (Ruling 28).
                $patch['launch'] = null;
                $patch['last_import'] = null;
                $columns = ['last_launch'];
            }
            foreach ($columns as $column) {
                $value = json_decode((string) ($row[$column] ?? ''), true);
                if (is_array($value) && array_key_exists('jobId', $value)) {
                    unset($value['jobId']);
                    $patch[$column] = JsonValue::encode($value);
                }
            }
            if ([] !== $patch) {
                $wpdb->update($table, $patch, ['id' => (string) $row['id']]);
            }
        }
    }

    /**
     * Version 18: each job made before it gets its target entity from the template it ran. A job whose template has
     * none (it can't run) keeps `''`. Retention keeps 30 days of jobs, so there are few to read.
     */
    private function fillJobEntities(wpdb $wpdb): void
    {
        $table = $wpdb->prefix . 'fluximporter_jobs';
        $after = 0;
        // The table name is the safe prefix and a constant.
        $select = "SELECT id, template FROM {$table} WHERE id > %d AND entity = '' ORDER BY id ASC LIMIT %d";
        do {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query above, with its placeholders
            $sql = $wpdb->prepare($select, $after, self::ENTITY_FILL_BATCH); // @phpstan-ignore argument.type
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
            $rows = $wpdb->get_results((string) $sql, ARRAY_A);
            $rows = is_array($rows) ? $rows : [];
            $read = count($rows);
            $byEntity = [];
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $entity = \FluxImporter\Jobs\JobRepository::entityOf($row['template'] ?? null);
                if ('' !== $entity) {
                    $byEntity[$entity][] = $after;
                }
            }
            foreach ($byEntity as $entity => $ids) {
                $in = implode(', ', array_fill(0, count($ids), '%d'));
                $update = "UPDATE {$table} SET entity = %s WHERE id IN ({$in})";
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- one %d an id
                $sql = $wpdb->prepare($update, $entity, ...$ids); // @phpstan-ignore argument.type
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above
                $wpdb->query((string) $sql);
            }
        } while (self::ENTITY_FILL_BATCH === $read);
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
                        'The importer\'s name was shortened to fit %d characters',
                        TemplateRepository::NAME_MAX,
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

            // The notes are saved before anything they describe changes: a retry finds the same entries again.
            $later = [];
            [$keys, $kept] = $this->pendingKeys(ImporterMigration::keyFields($row), $wpdb, $id);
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
            $removed = $this->removedPosts($wpdb, $id);
            $drafted = count($removed);
            if ($drafted > 0) {
                $later[] = self::note('target', 'removed_posts', sprintf(
                    '%d %s the importer had marked removed (gone from its source) %s drafts now: the removed status '
                    . 'went with reconciliation',
                    $drafted,
                    1 === $drafted ? 'post' : 'posts',
                    1 === $drafted ? 'is' : 'are',
                ));
            }
            if ([] !== $later && ! $this->addNotes($later, $repository, $id)) {
                return sprintf(
                    'The migration notes of the template "%s" (%s) could not be saved: %s',
                    (string) ($row['name'] ?? ''),
                    $id,
                    '' !== $wpdb->last_error ? $wpdb->last_error : 'it changed while they were written',
                );
            }
            foreach ($keys as [$type, $object, $key]) {
                add_metadata($type, $object, self::META_KEY, wp_slash($key), true);
            }
            foreach ($removed as $post) {
                if (false !== $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $post])) {
                    clean_post_cache($post);
                }
            }
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name is safe prefix+constant
        $wpdb->query("DROP TABLE IF EXISTS {$importers}");

        return null;
    }

    /**
     * A free template name from the importer's, at most `TemplateRepository::NAME_MAX` characters with its " (2)",
     * and whether the importer's name had to be cut to fit.
     *
     * @return array{0: string, 1: bool}
     */
    private function uniqueName(TemplateRepository $repository, string $name, string $id): array
    {
        $name = trim($name);
        $base = '' === $name ? 'Importer ' . substr($id, 0, 8) : $name;
        $n = 1;
        $candidate = TemplateRepository::fitName($base);
        while (null !== $repository->findByName($candidate)) {
            $candidate = TemplateRepository::fitName($base, ++$n);
        }
        $whole = $n > 1 ? sprintf('%s (%d)', $base, $n) : $base;

        return [$candidate, $candidate !== $whole];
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
     * Returns whether they were saved: false when the template is gone or another write got there first.
     *
     * @param list<array{path: string, code: string, message: string}> $notes
     */
    private function addNotes(array $notes, TemplateRepository $repository, string $id): bool
    {
        $row = $repository->find($id);
        if (null === $row) {
            return false;
        }
        $current = is_array($row['migration_notes'] ?? null)
            ? $row['migration_notes']
            : ['importer' => $id, 'notes' => [], 'filterRewriteNeeded' => false];
        $current['notes'] = array_merge(array_values((array) ($current['notes'] ?? [])), $notes);

        return null !== $repository->update($id, (int) $row['revision'], ['migration_notes' => $current]);
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private static function note(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /**
     * The `_flux_importer_key` (spec S12) each entry the importer wrote is to get, in the form the template's key
     * computes: the value of a one-field identity (`sku=A1` becomes `A1`), and the values of a composite one joined
     * by "|" in the key fields' order (`sku=A1` and `region=eu` joined by "\x1f" become `A1|eu`). A composite identity
     * whose parts don't name the key fields in order keeps its old form; the count says how many did. Entries that
     * have their key are left out.
     *
     * @param  list<string> $fields
     * @return array{0: list<array{0: string, 1: int, 2: string}>, 1: int} Each entry's meta type, id and key.
     */
    private function pendingKeys(array $fields, wpdb $wpdb, string $id): array
    {
        $tables = [
            'post' => [$wpdb->postmeta, 'post_id'],
            'user' => [$wpdb->usermeta, 'user_id'],
            'term' => [$wpdb->termmeta, 'term_id'],
        ];
        $keys = [];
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
                $keys[] = [$type, (int) $entry['object_id'], $key];
            }
        }

        return [$keys, $kept];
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
     * The importer's posts in the retired `removed` status, which move to `draft` keeping their key and owner:
     * WordPress no longer registers the status, so they would drop out of every list and the next run would duplicate
     * them.
     *
     * @return list<int>
     */
    private function removedPosts(wpdb $wpdb, string $id): array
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

        return array_values(array_map('intval', $ids));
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
