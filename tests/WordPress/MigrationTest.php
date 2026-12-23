<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Plugin;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\WordPressSite;

/**
 * Database version 6 (spec S14): every importer row becomes a template, its entries get their keys, and the
 * importers table goes. DDL ends the test transaction, so the test cleans up after itself.
 */
final class MigrationTest extends TestCase
{
    private const BOOKS = '0b6e1f8e-1111-4c4e-9a52-6c1b2f0d9a01';

    private const REGEX = '0b6e1f8e-2222-4c4e-9a52-6c1b2f0d9a02';

    private const SHOP = '0b6e1f8e-3333-4c4e-9a52-6c1b2f0d9a03';

    private const PAGES = '0b6e1f8e-4444-4c4e-9a52-6c1b2f0d9a04';

    /** @var list<int> */
    private array $posts = [];

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->posts as $id) {
            wp_delete_post($id, true);
        }
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        remove_all_filters('query');
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}fluximporter_templates WHERE id IN (%s, %s, %s, %s)",
            self::BOOKS,
            self::REGEX,
            self::SHOP,
            self::PAGES,
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE r FROM {$wpdb->prefix}fluximporter_records r JOIN {$wpdb->prefix}fluximporter_jobs j ON j.id = r.job_id"
            . ' WHERE j.template_id = %s',
            self::SHOP,
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE r FROM {$wpdb->prefix}fluximporter_journal r JOIN {$wpdb->prefix}fluximporter_jobs j ON j.id = r.job_id"
            . ' WHERE j.template_id = %s',
            self::SHOP,
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s",
            self::SHOP,
        ));
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}fluximporter_importers");
        update_option(Migrator::OPTION_NAME, FLUX_IMPORTER_DB_VERSION);
        delete_option(Migrator::FAILURE_OPTION);
        parent::tearDown();
    }

    public function test_a_migration_another_request_is_running_is_skipped_without_waiting(): void
    {
        $before = FLUX_IMPORTER_DB_VERSION - 1;
        update_option(Migrator::OPTION_NAME, $before);
        // Another request holds the migration's lock (an options row, as the schedules' locks are).
        add_option(Migrator::LOCK, (time() + 300) . ':other', '', false);

        $started = microtime(true);
        (new Migrator(FLUX_IMPORTER_DB_VERSION))->run();

        self::assertLessThan(1.0, microtime(true) - $started, 'it does not wait');
        self::assertSame($before, (int) get_option(Migrator::OPTION_NAME), 'left for the next request');

        delete_option(Migrator::LOCK);
        (new Migrator(FLUX_IMPORTER_DB_VERSION))->run();

        self::assertSame(FLUX_IMPORTER_DB_VERSION, (int) get_option(Migrator::OPTION_NAME));
        self::assertFalse(get_option(Migrator::LOCK), 'the lock is released');
    }

    public function test_version_7_adds_the_sources_table(): void
    {
        global $wpdb;
        update_option(Migrator::OPTION_NAME, Migrator::TEMPLATES_VERSION);

        (new Migrator(Migrator::SOURCES_VERSION))->run();

        $table = $wpdb->prefix . 'fluximporter_sources';
        self::assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)));
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}"); // phpcs:ignore WordPress.DB
        foreach (['kind', 'url', 'credential', 'config', 'delimiter', 'last_fetch', 'last_error', 'staged_id', 'fetch_state', 'revision'] as $column) {
            self::assertContains($column, $columns);
        }
        self::assertSame(Migrator::SOURCES_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_15_adds_min_records_to_schedules(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fluximporter_schedules';
        $wpdb->query("ALTER TABLE {$table} DROP COLUMN min_records"); // phpcs:ignore WordPress.DB
        update_option(Migrator::OPTION_NAME, Migrator::RECORDS_ENTITY_VERSION);

        (new Migrator(Migrator::SCHEDULE_MIN_RECORDS_VERSION))->run();

        self::assertContains('min_records', $wpdb->get_col("SHOW COLUMNS FROM {$table}")); // phpcs:ignore WordPress.DB
        self::assertSame(15, Migrator::SCHEDULE_MIN_RECORDS_VERSION);
        self::assertSame(Migrator::SCHEDULE_MIN_RECORDS_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_16_adds_notifications(): void
    {
        global $wpdb;
        $schedules = $wpdb->prefix . 'fluximporter_schedules';
        $table = $wpdb->prefix . 'fluximporter_notifications';
        $wpdb->query("ALTER TABLE {$schedules} DROP COLUMN notify"); // phpcs:ignore WordPress.DB
        $wpdb->query("DROP TABLE IF EXISTS {$table}"); // phpcs:ignore WordPress.DB
        update_option(Migrator::OPTION_NAME, Migrator::SCHEDULE_MIN_RECORDS_VERSION);

        (new Migrator(Migrator::NOTIFICATIONS_VERSION))->run();

        self::assertContains('notify', $wpdb->get_col("SHOW COLUMNS FROM {$schedules}")); // phpcs:ignore WordPress.DB
        self::assertSame(
            ['id', 'job_id', 'schedule_id', 'kind', 'recipient', 'sent_at', 'ok', 'error'],
            $wpdb->get_col("SHOW COLUMNS FROM {$table}"), // phpcs:ignore WordPress.DB
        );
        self::assertSame(16, Migrator::NOTIFICATIONS_VERSION);
        self::assertSame(Migrator::NOTIFICATIONS_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_17_adds_the_push_trigger_columns(): void
    {
        global $wpdb;
        $schedules = $wpdb->prefix . 'fluximporter_schedules';
        $wpdb->query("ALTER TABLE {$schedules} DROP COLUMN trigger_token_hash, DROP COLUMN last_trigger_at"); // phpcs:ignore WordPress.DB
        update_option(Migrator::OPTION_NAME, Migrator::NOTIFICATIONS_VERSION);

        (new Migrator(Migrator::TRIGGER_VERSION))->run();

        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$schedules}"); // phpcs:ignore WordPress.DB
        self::assertContains('trigger_token_hash', $columns);
        self::assertContains('last_trigger_at', $columns);
        self::assertSame(17, Migrator::TRIGGER_VERSION);
        self::assertSame(Migrator::TRIGGER_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_18_fills_job_entities_and_keys_records_by_entity(): void
    {
        global $wpdb;
        $jobs = $wpdb->prefix . 'fluximporter_jobs';
        $records = $wpdb->prefix . 'fluximporter_records';
        $wpdb->query("ALTER TABLE {$jobs} DROP COLUMN entity"); // phpcs:ignore WordPress.DB
        $wpdb->query("ALTER TABLE {$records} DROP INDEX idx_entity"); // phpcs:ignore WordPress.DB
        $now = gmdate('Y-m-d H:i:s');
        $job = static function (string $template) use ($wpdb, $jobs, $now): int {
            $wpdb->insert($jobs, [
                'template_id' => self::SHOP,
                'template' => $template,
                'source_kind' => 'upload',
                'format' => 'csv',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            return (int) $wpdb->insert_id;
        };
        $post = $job('{"version":1,"target":{"entity":"post","postType":"page"}}');
        $term = $job('{"version":1,"target":{"entity":"term","taxonomy":"category"}}');
        $broken = $job('not json');
        update_option(Migrator::OPTION_NAME, Migrator::TRIGGER_VERSION);

        (new Migrator(Migrator::ENTITY_INFO_VERSION))->run();

        $entity = static fn (int $id): mixed => $wpdb->get_row($wpdb->prepare("SELECT entity FROM {$jobs} WHERE id = %d", $id), ARRAY_A)['entity'] ?? null; // phpcs:ignore WordPress.DB
        self::assertSame(['post', 'term', ''], [$entity($post), $entity($term), $entity($broken)]);
        $index = $wpdb->get_col("SHOW INDEX FROM {$records} WHERE Key_name = 'idx_entity'", 4); // phpcs:ignore WordPress.DB
        self::assertSame(['entity_id', 'updated_at'], $index);
        self::assertSame(18, Migrator::ENTITY_INFO_VERSION);
        self::assertSame(Migrator::ENTITY_INFO_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_19_adds_the_sources_pinned_keys(): void
    {
        global $wpdb;
        $sources = $wpdb->prefix . 'fluximporter_sources';
        $wpdb->query("ALTER TABLE {$sources} DROP COLUMN pinned_keys"); // phpcs:ignore WordPress.DB
        update_option(Migrator::OPTION_NAME, Migrator::ENTITY_INFO_VERSION);

        (new Migrator(Migrator::SOURCE_PINS_VERSION))->run();

        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$sources}"); // phpcs:ignore WordPress.DB
        self::assertContains('pinned_keys', $columns);
        self::assertSame(19, Migrator::SOURCE_PINS_VERSION);
        self::assertSame(Migrator::SOURCE_PINS_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_version_20_removes_the_saved_ai_provider_key_and_model(): void
    {
        update_option(SettingsSchema::OPTION_NAME, [
            'ai'      => ['provider' => 'openai', 'api_key' => 'sk-old', 'model' => 'gpt-x', 'instructions' => 'Be brief'],
            'general' => ['last_import_columns' => ['post']],
            'other'   => ['kept' => true],
        ]);
        update_option(Migrator::OPTION_NAME, Migrator::SOURCE_PINS_VERSION);

        (new Migrator(Migrator::RETIRED_AI_KEYS_VERSION))->run();

        self::assertSame(20, Migrator::RETIRED_AI_KEYS_VERSION);
        self::assertSame(
            [
                'ai'      => ['instructions' => 'Be brief'],
                'general' => ['last_import_columns' => ['post']],
                'other'   => ['kept' => true],
            ],
            get_option(SettingsSchema::OPTION_NAME),
            'only the provider, key and model go',
        );
        self::assertSame(Migrator::RETIRED_AI_KEYS_VERSION, (int) get_option(Migrator::OPTION_NAME));
        delete_option(SettingsSchema::OPTION_NAME);
    }

    public function test_version_21_adds_the_child_columns_and_the_journals_seq_index(): void
    {
        global $wpdb;
        update_option(Migrator::OPTION_NAME, Migrator::RETIRED_AI_KEYS_VERSION);

        (new Migrator(Migrator::CHILD_RECORDS_VERSION))->run();

        $records = $wpdb->prefix . 'fluximporter_records';
        $journal = $wpdb->prefix . 'fluximporter_journal';
        $recordColumns = $wpdb->get_col("SHOW COLUMNS FROM {$records}"); // phpcs:ignore WordPress.DB
        $journalColumns = $wpdb->get_col("SHOW COLUMNS FROM {$journal}"); // phpcs:ignore WordPress.DB
        foreach (['child_map', 'parent_key', 'children'] as $column) {
            self::assertContains($column, $recordColumns);
        }
        foreach (['child_map', 'parent_key'] as $column) {
            self::assertContains($column, $journalColumns);
        }
        $indexes = $wpdb->get_col("SHOW INDEX FROM {$journal} WHERE Key_name = 'job_seq'", 4); // phpcs:ignore WordPress.DB
        self::assertSame(['job_id', 'seq', 'id'], $indexes, 'rollbacks read the journal newest seq first');
        self::assertSame(21, Migrator::CHILD_RECORDS_VERSION);
        self::assertSame(Migrator::CHILD_RECORDS_VERSION, FLUX_IMPORTER_DB_VERSION);
        self::assertSame(Migrator::CHILD_RECORDS_VERSION, (int) get_option(Migrator::OPTION_NAME));
    }

    public function test_v5_importer_rows_become_templates(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert("{$wpdb->prefix}fluximporter_importers", [
            'id'            => self::BOOKS,
            'name'          => 'Books',
            'description'   => 'Nightly book feed',
            'source_type'   => 'file',
            'source_config' => wp_json_encode(['file_type' => 'csv', 'file_id' => 3]),
            'field_mapping' => wp_json_encode([
                'unique_fields' => ['isbn'],
                'title_source'  => 'title',
                'price'         => 'meta_price',
                'genre'         => 'tax_category',
                'filters'       => [['field' => 'stock', 'operator' => 'greater_than', 'value' => '0']],
            ]),
            'post_type'     => 'post',
            'entity_type'   => 'post',
            'status'        => 'published',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $wpdb->insert("{$wpdb->prefix}fluximporter_importers", [
            'id'            => self::REGEX,
            'name'          => 'Books',
            'source_type'   => 'file',
            'source_config' => wp_json_encode(['file_type' => 'json', 'data_path' => 'items']),
            'field_mapping' => wp_json_encode([
                'unique_field' => 'sku',
                'title_source' => 'name',
                'filters'      => [['field' => 'sku', 'operator' => 'regex', 'value' => '/^A/']],
            ]),
            'post_type'     => 'post',
            'entity_type'   => 'post',
            'status'        => 'draft',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        $post = wp_insert_post(['post_title' => 'Dune', 'post_status' => 'publish']);
        self::assertIsInt($post);
        $this->posts[] = $post;
        update_post_meta($post, '_flux_importer_id', self::BOOKS);
        update_post_meta($post, '_flux_unique_value', 'isbn=9780441013593');
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame(6, (int) get_option(Migrator::OPTION_NAME));
        self::assertNull($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', "{$wpdb->prefix}fluximporter_importers")));

        $repository = new TemplateRepository($wpdb);
        $books = $repository->find(self::BOOKS);
        self::assertNotNull($books);
        self::assertSame('Books', $books['name']);
        self::assertSame('Nightly book feed', $books['description']);
        $template = Template::fromValidated((array) $books['template']);
        self::assertSame(['from' => 'isbn'], $template->key());
        self::assertSame(self::BOOKS, $template->owner());
        self::assertNotNull($template->filter());
        self::assertSame(['meta:price', 'post_title'], array_keys($template->fields()));
        self::assertSame(['category'], array_keys($template->taxonomies()));
        self::assertSame([], (new TemplateValidator(new WordPressSite()))->validate($books['template']));
        self::assertSame([], (new TemplateValidator(new WordPressSite()))->checkSite($template));
        self::assertFalse($books['migration_notes']['filterRewriteNeeded']);
        self::assertSame(self::BOOKS, $books['migration_notes']['importer']);
        self::assertSame('published', $books['migration_notes']['original']['status']);
        self::assertContains('file', array_column($books['migration_notes']['notes'], 'code'));

        $regex = $repository->find(self::REGEX);
        self::assertNotNull($regex);
        self::assertSame('Books (2)', $regex['name']);
        self::assertTrue($regex['migration_notes']['filterRewriteNeeded']);
        self::assertSame(
            [['field' => 'sku', 'operator' => 'regex', 'value' => '/^A/']],
            $regex['migration_notes']['original']['field_mapping']['filters'],
        );

        self::assertSame('9780441013593', get_post_meta($post, Migrator::META_KEY, true));

        // A second run finds nothing left to do.
        update_option(Migrator::OPTION_NAME, 5);
        (new Migrator(Migrator::TEMPLATES_VERSION))->run();
        self::assertCount(1, get_post_meta($post, Migrator::META_KEY));
    }

    public function test_composite_keys_are_rewritten_so_the_first_run_updates(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::SHOP, 'Shop', [
            'unique_fields' => ['sku', 'region'],
            'title_source'  => 'name',
        ]);
        $kept = $this->post('Widget', self::SHOP, "sku=A1\x1fregion=eu");
        $odd = $this->post('Odd', self::SHOP, "sku=A2\x1fcolour=red");
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame('A1|eu', get_post_meta($kept, Migrator::META_KEY, true));
        // A part that doesn't start with its field: the old key is kept, and a note says so.
        self::assertSame("sku=A2\x1fcolour=red", get_post_meta($odd, Migrator::META_KEY, true));
        $row = (new TemplateRepository($wpdb))->find(self::SHOP);
        self::assertNotNull($row);
        $notes = self::notes($row);
        self::assertStringContainsString('rewrote', $notes['composite_key']);
        self::assertStringNotContainsString('next import', $notes['composite_key']);
        self::assertStringContainsString('1 entry', $notes['composite_key_kept']);

        // The template's first run finds the entry by its rewritten key and updates it.
        $csv = (string) tempnam(get_temp_dir(), 'shop-');
        $this->files[] = $csv;
        file_put_contents($csv, "sku,region,name\nA1,eu,Widget v2\n");
        $runner = Plugin::getInstance()->container()->get(JobRunner::class);
        $job = $runner->runToEnd($runner->create(self::SHOP, new JobSource(JobSource::FILE, $csv)));
        self::assertSame(['created' => 0, 'updated' => 1], [
            'created' => $job['counters']['created'],
            'updated' => $job['counters']['updated'],
        ]);
        self::assertSame('Widget v2', get_post($kept)->post_title ?? null);
    }

    public function test_importers_sharing_a_target_are_told_of_each_other(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        $this->importer(self::SHOP, 'Shop', ['unique_field' => 'sku', 'title_source' => 'name']);
        $this->importer(self::PAGES, 'Pages', ['unique_field' => 'slug', 'title_source' => 'title'], 'page');
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        $repository = new TemplateRepository($wpdb);
        $books = self::notes((array) $repository->find(self::BOOKS));
        $shop = self::notes((array) $repository->find(self::SHOP));
        self::assertStringContainsString('"Shop"', $books['shared_target']);
        self::assertStringContainsString('"Books"', $shop['shared_target']);
        self::assertArrayNotHasKey('shared_target', self::notes((array) $repository->find(self::PAGES)));
    }

    public function test_removed_posts_become_drafts_with_their_key(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        $gone = $this->post('Gone', self::BOOKS, 'isbn=1');
        $wpdb->update($wpdb->posts, ['post_status' => 'removed'], ['ID' => $gone]);
        clean_post_cache($gone);
        $live = $this->post('Live', self::BOOKS, 'isbn=2');
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame('draft', get_post_status($gone));
        self::assertSame('publish', get_post_status($live));
        self::assertSame('1', get_post_meta($gone, Migrator::META_KEY, true));
        self::assertSame(self::BOOKS, get_post_meta($gone, Migrator::META_OWNER, true));
        $notes = self::notes((array) (new TemplateRepository($wpdb))->find(self::BOOKS));
        self::assertStringContainsString('1 post', $notes['removed_posts']);
    }

    public function test_an_importer_whose_template_exists_is_not_converted_again(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        $post = $this->post('Dune', self::BOOKS, 'isbn=9780441013593');
        $repository = new TemplateRepository($wpdb);
        $mine = [
            'version' => 1,
            'key'     => ['from' => 'code'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ];
        self::assertNotNull($repository->create('Mine', 'Kept', $mine, self::BOOKS));
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        $row = $repository->find(self::BOOKS);
        self::assertNotNull($row);
        self::assertSame(['Mine', 'Kept', 1, null], [$row['name'], $row['description'], $row['revision'], $row['migration_notes']]);
        self::assertSame(['from' => 'code'], json_decode((string) wp_json_encode($row['template']), true)['key']);
        // Its entries still get their keys, and the table still goes.
        self::assertSame('9780441013593', get_post_meta($post, Migrator::META_KEY, true));
        self::assertSame(6, (int) get_option(Migrator::OPTION_NAME));
        self::assertNull($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', "{$wpdb->prefix}fluximporter_importers")));
    }

    public function test_a_failed_save_keeps_the_table_and_the_version_and_says_so(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        update_option(Migrator::OPTION_NAME, 5);
        $table = $wpdb->prefix . 'fluximporter_templates';
        add_filter('query', static fn (string $q): string => str_starts_with($q, "INSERT INTO `{$table}`") ? 'SELECT nope FROM nowhere' : $q);
        $suppress = $wpdb->suppress_errors(true);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        $wpdb->suppress_errors($suppress);
        remove_all_filters('query');
        self::assertSame(5, (int) get_option(Migrator::OPTION_NAME));
        self::assertSame(
            "{$wpdb->prefix}fluximporter_importers",
            $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', "{$wpdb->prefix}fluximporter_importers")),
        );
        self::assertNull((new TemplateRepository($wpdb))->find(self::BOOKS));
        $failure = get_option(Migrator::FAILURE_OPTION);
        self::assertIsArray($failure);
        self::assertStringContainsString('"Books"', (string) $failure['message']);

        // Administrators see why on every admin screen until a retry succeeds.
        wp_set_current_user(1);
        ob_start();
        self::adminNotices();
        $notice = (string) ob_get_clean();
        self::assertStringContainsString('notice-error is-dismissible', $notice);
        self::assertStringContainsString('Books', $notice);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame(6, (int) get_option(Migrator::OPTION_NAME));
        self::assertFalse(get_option(Migrator::FAILURE_OPTION));
        ob_start();
        self::adminNotices();
        self::assertStringNotContainsString('Books', (string) ob_get_clean());
    }

    public function test_a_failing_migration_logs_and_records_it_once_an_hour(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        update_option(Migrator::OPTION_NAME, 5);
        $table = $wpdb->prefix . 'fluximporter_templates';
        add_filter('query', static fn (string $q): string => str_starts_with($q, "INSERT INTO `{$table}`") ? 'SELECT nope FROM nowhere' : $q);
        $suppress = $wpdb->suppress_errors(true);
        $log = (string) tempnam(get_temp_dir(), 'flux-log-');
        $this->files[] = $log;
        $was = ini_set('error_log', $log);
        $lines = static fn (): int => count(array_filter(explode("\n", (string) file_get_contents($log))));

        try {
            (new Migrator(Migrator::TEMPLATES_VERSION))->run();
            $first = get_option(Migrator::FAILURE_OPTION);
            // Every request tries again, but within the hour the same failure isn't logged or written again.
            update_option(Migrator::FAILURE_OPTION, ['message' => $first['message'], 'at' => gmdate('c', time() - 600)], false);
            $recorded = get_option(Migrator::FAILURE_OPTION);
            (new Migrator(Migrator::TEMPLATES_VERSION))->run();
            $afterRetry = [$lines(), get_option(Migrator::FAILURE_OPTION)];
            update_option(Migrator::FAILURE_OPTION, ['message' => $first['message'], 'at' => gmdate('c', time() - 3700)], false);
            (new Migrator(Migrator::TEMPLATES_VERSION))->run();
            $afterHour = [$lines(), get_option(Migrator::FAILURE_OPTION)];
            update_option(Migrator::FAILURE_OPTION, ['message' => 'Another failure', 'at' => gmdate('c')], false);
            (new Migrator(Migrator::TEMPLATES_VERSION))->run();
            $afterChange = $lines();
        } finally {
            ini_set('error_log', false === $was ? '' : $was);
            $wpdb->suppress_errors($suppress);
            remove_all_filters('query');
        }

        self::assertSame([1, $recorded], $afterRetry);
        self::assertSame(2, $afterHour[0]);
        self::assertGreaterThan(time() - 60, strtotime((string) $afterHour[1]['at']));
        self::assertSame(3, $afterChange, 'A different failure is logged at once');
        self::assertSame(5, (int) get_option(Migrator::OPTION_NAME));
        wp_set_current_user(1);
        ob_start();
        self::adminNotices();
        self::assertStringContainsString('Books', (string) ob_get_clean());
    }

    public function test_notes_that_cannot_be_saved_stop_the_migration_before_anything_changes(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $this->importer(self::BOOKS, 'Books', ['unique_field' => 'isbn', 'title_source' => 'title']);
        $gone = $this->post('Gone', self::BOOKS, 'isbn=1');
        $wpdb->update($wpdb->posts, ['post_status' => 'removed'], ['ID' => $gone]);
        clean_post_cache($gone);
        update_option(Migrator::OPTION_NAME, 5);
        $table = $wpdb->prefix . 'fluximporter_templates';
        add_filter('query', static fn (string $q): string => str_starts_with($q, "UPDATE `{$table}`") ? 'SELECT nope FROM nowhere' : $q);
        $suppress = $wpdb->suppress_errors(true);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        $wpdb->suppress_errors($suppress);
        remove_all_filters('query');
        self::assertSame(5, (int) get_option(Migrator::OPTION_NAME));
        self::assertStringContainsString('notes', (string) (get_option(Migrator::FAILURE_OPTION)['message'] ?? ''));
        self::assertSame('removed', get_post_status($gone), 'Nothing moves until its note is saved');

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame(6, (int) get_option(Migrator::OPTION_NAME));
        self::assertSame('draft', get_post_status($gone));
        $notes = (array) ((new TemplateRepository($wpdb))->find(self::BOOKS)['migration_notes']['notes'] ?? []);
        self::assertSame(['removed_posts'], array_values(array_filter(
            array_column($notes, 'code'),
            static fn (string $code): bool => 'removed_posts' === $code,
        )));
    }

    public function test_a_name_cut_to_fit_its_number_is_noted(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $name = str_repeat('Abcdefghij', 9) . 'Abcdefgh';
        $this->importer(self::BOOKS, $name, ['unique_field' => 'isbn', 'title_source' => 'title']);
        $this->importer(self::SHOP, $name, ['unique_field' => 'sku', 'title_source' => 'name']);
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        $repository = new TemplateRepository($wpdb);
        self::assertSame($name, $repository->find(self::BOOKS)['name'] ?? null);
        self::assertArrayNotHasKey('name_shortened', self::notes((array) $repository->find(self::BOOKS)));
        self::assertSame(mb_substr($name, 0, 96) . ' (2)', $repository->find(self::SHOP)['name'] ?? null);
        self::assertArrayHasKey('name_shortened', self::notes((array) $repository->find(self::SHOP)));
    }

    public function test_a_long_name_is_shortened_to_fit(): void
    {
        global $wpdb;
        $this->createImportersTable();
        $long = str_repeat('Abcdefghij', 25);
        $this->importer(self::BOOKS, $long, ['unique_field' => 'isbn', 'title_source' => 'title']);
        $this->importer(self::SHOP, $long, ['unique_field' => 'sku', 'title_source' => 'name']);
        update_option(Migrator::OPTION_NAME, 5);

        (new Migrator(Migrator::TEMPLATES_VERSION))->run();

        self::assertSame(6, (int) get_option(Migrator::OPTION_NAME));
        $repository = new TemplateRepository($wpdb);
        $first = (string) ($repository->find(self::BOOKS)['name'] ?? '');
        $second = (string) ($repository->find(self::SHOP)['name'] ?? '');
        self::assertSame(100, mb_strlen($first));
        self::assertStringEndsWith(' (2)', $second);
        self::assertSame(100, mb_strlen($second));
        self::assertArrayHasKey('name_shortened', self::notes((array) $repository->find(self::BOOKS)));
    }

    /**
     * @param array<string, mixed> $mapping
     */
    private function importer(string $id, string $name, array $mapping, string $postType = 'post'): void
    {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert("{$wpdb->prefix}fluximporter_importers", [
            'id'            => $id,
            'name'          => $name,
            'source_type'   => 'file',
            'source_config' => wp_json_encode(['file_type' => 'csv', 'file_id' => 1]),
            'field_mapping' => wp_json_encode($mapping),
            'post_type'     => $postType,
            'entity_type'   => 'post',
            'status'        => 'published',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
    }

    private function post(string $title, string $owner, string $identity): int
    {
        $post = wp_insert_post(['post_title' => $title, 'post_status' => 'publish']);
        self::assertIsInt($post);
        $this->posts[] = $post;
        update_post_meta($post, '_flux_importer_id', $owner);
        update_post_meta($post, '_flux_unique_value', wp_slash($identity));

        return $post;
    }

    /**
     * The template's migration notes by code.
     *
     * @param  array<string, mixed> $row
     * @return array<string, string>
     */
    private static function notes(array $row): array
    {
        $out = [];
        foreach ((array) ($row['migration_notes']['notes'] ?? []) as $note) {
            $out[(string) $note['code']] = (string) $note['message'];
        }

        return $out;
    }

    private function createImportersTable(): void
    {
        global $wpdb;
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}fluximporter_importers (
            id varchar(36) NOT NULL,
            name varchar(255) NOT NULL,
            description text,
            source_type varchar(50) NOT NULL,
            source_config longtext,
            field_mapping longtext,
            post_type varchar(50) DEFAULT 'post',
            entity_type varchar(20) NOT NULL DEFAULT 'post',
            unique_field varchar(255) DEFAULT NULL,
            status varchar(20) DEFAULT 'draft',
            settings longtext,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id)
        ) {$wpdb->get_charset_collate()}");
    }

    public function test_version_10_forgets_the_log_ids_schedules_kept(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fluximporter_schedules';
        $id = '0b6e1f8e-5555-4c4e-9a52-6c1b2f0d9a05';
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert($table, [
            'id' => $id,
            'name' => 'Nightly',
            'template_id' => self::SHOP,
            'template_revision' => 1,
            'source_id' => self::BOOKS,
            'source_pin' => str_repeat('a', 64),
            'cron' => '0 3 * * *',
            'launch' => (string) wp_json_encode(['phase' => 'job', 'claimedAt' => '2026-11-30T03:00:00Z', 'jobId' => 7]),
            'last_launch' => (string) wp_json_encode(['at' => '2026-11-29T03:00:00Z', 'outcome' => 'started', 'jobId' => 6]),
            'last_import' => (string) wp_json_encode(['sha256' => str_repeat('b', 64), 'jobId' => 6, 'at' => '2026-11-29T03:00:00Z']),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        update_option(Migrator::OPTION_NAME, Migrator::TEMPLATE_REMAP_VERSION);

        try {
            (new Migrator(Migrator::JOBS_VERSION))->run();
            $row = $wpdb->get_row($wpdb->prepare("SELECT launch, last_launch, last_import FROM {$table} WHERE id = %s", $id), ARRAY_A);
        } finally {
            $wpdb->delete($table, ['id' => $id]);
        }

        self::assertNull($row['launch'], 'the launch in flight ran a slice 1 log, which no job continues');
        self::assertSame(['at' => '2026-11-29T03:00:00Z', 'outcome' => 'started'], json_decode((string) $row['last_launch'], true));
        self::assertNull($row['last_import'], 'the abandoned import is not taken as done: the same file imports again');
    }

    public function test_version_10_keeps_what_an_idle_schedule_last_imported(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fluximporter_schedules';
        $id = '0b6e1f8e-6666-4c4e-9a52-6c1b2f0d9a06';
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->insert($table, [
            'id' => $id,
            'name' => 'Idle',
            'template_id' => self::SHOP,
            'template_revision' => 1,
            'source_id' => self::BOOKS,
            'source_pin' => str_repeat('a', 64),
            'cron' => '0 3 * * *',
            'last_import' => (string) wp_json_encode(['sha256' => str_repeat('c', 64), 'jobId' => 4, 'at' => '2026-11-28T03:00:00Z']),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        update_option(Migrator::OPTION_NAME, Migrator::TEMPLATE_REMAP_VERSION);

        try {
            (new Migrator(Migrator::JOBS_VERSION))->run();
            $row = $wpdb->get_row($wpdb->prepare("SELECT last_import FROM {$table} WHERE id = %s", $id), ARRAY_A);
        } finally {
            $wpdb->delete($table, ['id' => $id]);
        }

        self::assertSame(['sha256' => str_repeat('c', 64), 'at' => '2026-11-28T03:00:00Z'], json_decode((string) $row['last_import'], true));
    }

    /**
     * Fires `admin_notices` with only the plugin's notice. Once a test has loaded wp-admin/includes/admin.php
     * (AdminFixtures does), core's privacy-policy notice is hooked too, and it reads a current screen these tests
     * don't have.
     */
    private static function adminNotices(): void
    {
        $privacy = has_action('admin_notices', ['WP_Privacy_Policy_Content', 'notice']);
        if (false !== $privacy) {
            remove_action('admin_notices', ['WP_Privacy_Policy_Content', 'notice'], $privacy);
        }
        try {
            do_action('admin_notices');
        } finally {
            if (false !== $privacy) {
                add_action('admin_notices', ['WP_Privacy_Policy_Content', 'notice'], $privacy);
            }
        }
    }
}
