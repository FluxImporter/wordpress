<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Admin;

use FluxImporter\Admin\ImportListColumn;
use FluxImporter\Admin\ImportMetaBox;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Plugin;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Query;

/**
 * The "Last import" column of the post lists (WordPress Task 31; spec "Platform notes", item 9; EmDash Task 35's
 * content-list column): off until the settings turn it on for a post type, one query for a page of posts, and every
 * value escaped.
 */
final class ImportListColumnTest extends TestCase
{
    use AdminFixtures;
    use JobFixtures {
        drive as private driveJob;
    }

    /** @var list<ImportListColumn> */
    private array $hooked = [];

    /** The main query before the test put a list's query in its place. */
    private mixed $mainQuery = null;

    /**
     * Runs the job to its end and pins its rows after the last run's (`pinRun()`): the column names the run that wrote
     * the post last.
     *
     * @return array<string, mixed>
     */
    private function drive(int $id): array
    {
        $job = $this->driveJob($id);
        self::pinRun($id);

        return $job;
    }

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->loadAdmin();
        $this->mainQuery = $GLOBALS['wp_query'] ?? null;
    }

    protected function tearDown(): void
    {
        foreach ($this->hooked as $column) {
            self::unhook($column);
        }
        $this->unloadAdmin();
        $this->removeTempFiles();
        $GLOBALS['wp_query'] = $this->mainQuery;
        parent::tearDown();
    }

    /**
     * A new column, its hooks added as `admin_init` adds them; the columns hooked before it are taken off.
     */
    private function hooked(): ImportListColumn
    {
        foreach ($this->hooked as $old) {
            self::unhook($old);
        }
        $c = Plugin::getInstance()->container();
        $column = new ImportListColumn($c->get(RecordRepository::class), $c->get(SettingsStore::class));
        $column->hook();
        $this->hooked[] = $column;

        return $column;
    }

    private static function unhook(ImportListColumn $column): void
    {
        foreach (get_post_types() as $type) {
            remove_filter("manage_{$type}_posts_columns", [$column, 'columns']);
            remove_action("manage_{$type}_posts_custom_column", [$column, 'cell']);
        }
    }

    /**
     * @param list<string> $types
     */
    private function enable(array $types): void
    {
        $saved = $this->call('PATCH', '/settings', ['general' => ['last_import_columns' => $types]]);
        self::assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
    }

    private static function csv(string $prefix, int ...$numbers): string
    {
        $csv = "sku,name,price\n";
        foreach ($numbers as $n) {
            $csv .= sprintf("%s%d,Item %d,%d\n", $prefix, $n, $n, $n);
        }

        return $csv;
    }

    /**
     * The cells of `$ids`, rendered as the list table renders a page of them.
     *
     * @param  list<int> $ids
     * @return array<int, string>
     */
    private static function cells(string $type, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = self::printed(static function () use ($type, $id): void {
                do_action("manage_{$type}_posts_custom_column", ImportListColumn::COLUMN, $id);
            });
        }

        return $out;
    }

    public function test_column_off_by_default_and_on_per_post_type(): void
    {
        self::assertSame([], get_option(SettingsSchema::OPTION_NAME)['general']['last_import_columns'] ?? []);
        $settings = $this->call('GET', '/settings')->get_data();
        self::assertSame([], $settings['data']['values']['general']['last_import_columns']);
        $columns = ['cb' => '<input type="checkbox" />', 'title' => 'Title', 'date' => 'Date'];
        $this->hooked();
        self::assertSame($columns, apply_filters('manage_post_posts_columns', $columns), 'off by default');

        $this->enable(['page']);
        $column = $this->hooked();
        self::assertSame($columns, apply_filters('manage_post_posts_columns', $columns));
        self::assertSame(
            ['cb' => '<input type="checkbox" />', 'title' => 'Title', ImportListColumn::COLUMN => 'Last import', 'date' => 'Date'],
            apply_filters('manage_page_posts_columns', $columns),
            'on for pages, before the date',
        );
        self::assertSame(['title' => 'Title', ImportListColumn::COLUMN => 'Last import'], $column->columns(['title' => 'Title']));

        // Only post type names are kept, and someone who can't manage the importer gets no column.
        foreach ([['Not A Type!'], 'page', [7], array_fill(0, 101, 'page')] as $invalid) {
            $refused = $this->call('PATCH', '/settings', ['general' => ['last_import_columns' => $invalid]]);
            self::assertSame(422, $refused->get_status(), (string) wp_json_encode($invalid));
        }
        $this->enable(['post', 'page', 'post']);
        self::assertSame(['post', 'page'], $this->call('GET', '/settings')->get_data()['data']['values']['general']['last_import_columns']);
        $editor = wp_insert_user(['user_login' => 'column-editor', 'user_pass' => 'x', 'role' => 'editor']);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        $this->hooked();
        self::assertSame($columns, apply_filters('manage_post_posts_columns', $columns));
    }

    public function test_one_query_per_list_page(): void
    {
        $this->enable(['post']);
        $templateId = $this->saveTemplate('Column page', ['rules' => ['owner' => 'column-page']] + self::postsTemplate());
        $this->import($templateId, $this->upload(self::csv('LC', 1, 2, 3, 4, 5)));
        $this->import($templateId, $this->upload(self::csv('LC', 1, 2, 3)));
        $imported = array_map(static fn (int $n): int => self::postFor('LC' . $n)->ID, [1, 2, 3, 4, 5]);
        $plain = [];
        foreach ([1, 2] as $n) {
            $id = wp_insert_post(['post_title' => 'Plain ' . $n, 'post_status' => 'publish']);
            self::assertIsInt($id);
            $plain[] = $id;
        }
        $ids = [...$imported, ...$plain];
        // The list's own query, which loads the page's posts and their meta.
        $GLOBALS['wp_query'] = new WP_Query(['post_type' => 'post', 'post__in' => $ids, 'posts_per_page' => 20, 'orderby' => 'post__in']);
        $this->hooked();

        $queries = 0;
        $count = static function (string $sql) use (&$queries): string {
            ++$queries;
            return $sql;
        };
        add_filter('query', $count);
        $cells = self::cells('post', $ids);
        remove_filter('query', $count);
        self::assertSame(1, $queries, 'one query for the page');

        foreach ([1, 2, 3] as $n) {
            self::assertMatchesRegularExpression('/>Today \d\d:\d\d UTC · <span class="flux-importer-status is-unchanged">Unchanged<\/span><\/span>/u', $cells[$imported[$n - 1]]);
        }
        foreach ([4, 5] as $n) {
            self::assertMatchesRegularExpression('/>Today \d\d:\d\d UTC · <span class="flux-importer-status is-created">Created<\/span><\/span>/u', $cells[$imported[$n - 1]]);
        }
        foreach ($plain as $id) {
            self::assertStringContainsString('Not imported', $cells[$id]);
            self::assertStringNotContainsString('UTC', $cells[$id]);
        }

        // Quick Edit renders one row outside the list's query: that row is still answered.
        $GLOBALS['wp_query'] = new WP_Query(['post__in' => [0]]);
        $this->hooked();
        self::assertMatchesRegularExpression('/Today \d\d:\d\d UTC · <span class="flux-importer-status is-created">Created<\/span>/u', self::cells('post', [$imported[4]])[$imported[4]]);
    }

    public function test_one_query_per_list_page_of_pages(): void
    {
        $this->enable(['page']);
        $template = ['target' => ['entity' => 'post', 'postType' => 'page'], 'rules' => ['owner' => 'column-pages']]
            + self::postsTemplate();
        $this->import($this->saveTemplate('Column pages', $template), $this->upload(self::csv('LP', 1, 2, 3, 4)));
        $pages = array_map(static fn (int $n): int => self::postFor('LP' . $n)->ID, [1, 2, 3, 4]);
        // "Item 1" under "Item 4": the list shows it last, after its parent, while its query reads it first.
        self::assertSame($pages[0], wp_update_post(['ID' => $pages[0], 'post_parent' => $pages[3]]));
        $plain = wp_insert_post(['post_type' => 'page', 'post_title' => 'Plain page', 'post_status' => 'publish']);
        self::assertIsInt($plain);
        $ids = [...$pages, $plain];

        // The Pages list, as edit.php renders it: a query of ids and parents, then rows in the tree's order.
        $html = $this->pagesList($ids, $queries);
        self::assertSame(1, $queries, 'one query for the page');
        self::assertSame(4, substr_count($html, ' · <span class="flux-importer-status is-created">Created</span></span>'), $html);
        self::assertSame(1, substr_count($html, 'Not imported'));

        // Rows rendered where nothing loaded their meta: the column reads it once, then asks once.
        $html = $this->pagesList($ids, $queries, false);
        self::assertSame(2, $queries, 'one query for the meta and one for the imports');
        self::assertSame(4, substr_count($html, ' · <span class="flux-importer-status is-created">Created</span></span>'), $html);
    }

    /**
     * The rows of a page of the Pages list, with the queries the column made for them: rendered by core's list table
     * when `$table`, or one cell after another in the tree's order with no meta loaded.
     *
     * @param list<int> $ids
     */
    private function pagesList(array $ids, ?int &$queries, bool $table = true): string
    {
        $GLOBALS['wp_query'] = new WP_Query([
            'post_type' => 'page',
            'post_status' => 'any',
            'post__in' => $ids,
            'orderby' => 'menu_order title',
            'order' => 'asc',
            'posts_per_page' => -1,
            'fields' => 'id=>parent',
        ]);
        foreach ($ids as $id) {
            clean_post_cache($id);
        }
        $this->hooked();
        $queries = 0;
        $counting = false;
        $count = static function (string $sql) use (&$queries, &$counting): string {
            $queries += $counting ? 1 : 0;
            return $sql;
        };
        $on = static function () use (&$counting): void {
            $counting = true;
        };
        $off = static function () use (&$counting): void {
            $counting = false;
        };
        $screen = $GLOBALS['current_screen'] ?? null;
        add_filter('query', $count);
        add_action('manage_page_posts_custom_column', $on, 9);
        add_action('manage_page_posts_custom_column', $off, 11);
        try {
            if ($table) {
                set_current_screen('edit-page');
                $list = _get_list_table('WP_Posts_List_Table', ['screen' => 'edit-page']);
                self::assertInstanceOf(\WP_Posts_List_Table::class, $list);
                (new \ReflectionProperty($list, 'hierarchical_display'))->setValue($list, true);
                // What the list's `prepare_items()` sets: the rows a page shows.
                $GLOBALS['per_page'] = 20;
                return self::printed(static fn () => $list->display_rows());
            }
            $order = [$ids[1], $ids[2], $ids[3], $ids[0], $ids[4]];

            return implode('', self::cells('page', $order));
        } finally {
            remove_filter('query', $count);
            remove_action('manage_page_posts_custom_column', $on, 9);
            remove_action('manage_page_posts_custom_column', $off, 11);
            $GLOBALS['current_screen'] = $screen;
            unset($GLOBALS['per_page']);
        }
    }

    public function test_output_escaped(): void
    {
        $this->enable(['post']);
        $name = 'Shop <script>alert("t")</script> & "feed"';
        $templateId = $this->saveTemplate($name, ['rules' => ['owner' => 'column-escape']] + self::postsTemplate());
        $key = '<img src=x onerror=alert(1)>"\'';
        $csv = "sku,name,price\n" . '"' . str_replace('"', '""', $key) . "\",Escaped,1\n";
        $this->import($templateId, $this->upload($csv));
        $post = self::postFor($key);
        $GLOBALS['wp_query'] = new WP_Query(['post__in' => [$post->ID]]);
        $this->hooked();

        $cell = self::cells('post', [$post->ID])[$post->ID];
        self::assertStringNotContainsString('<script>', $cell);
        self::assertStringContainsString(
            'title="Imported by Shop &lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt; &amp; &quot;feed&quot;, last run',
            $cell,
        );

        $box = Plugin::getInstance()->container()->get(ImportMetaBox::class);
        $html = self::printed(static fn () => $box->render($post));
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('Imported by Shop &lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt; &amp; &quot;feed&quot;, last run', $html);
        self::assertStringContainsString('<code>&lt;img src=x onerror=alert(1)&gt;&quot;&#039;</code>', $html);
    }
}
