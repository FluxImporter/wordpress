<?php

declare(strict_types=1);

namespace FluxImporter\Admin;

use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Settings\SettingsStore;
use WP_Post;

/**
 * The "Last import" column of the post lists (WordPress Task 31; spec "Platform notes", item 9; EmDash Task 35's
 * content-list column, `admin/entry/ImportColumn.tsx`): when the post's latest import ran and what it did, such as
 * "Today 10:14 UTC · Updated", with "Imported by …" as its tooltip; a dash for a post Flux doesn't own.
 *
 * Off by default: the settings turn it on per post type (`general.last_import_columns`), and only those who can manage
 * the importer see it. A list page costs one query, `RecordRepository::latestForEntities()`, asked for the page's
 * posts the first time a cell needs one (up to `BATCH` posts a query).
 */
final class ImportListColumn
{
    public const COLUMN = 'flux_importer_last_import';

    /** The most posts one query asks about. */
    public const BATCH = 100;

    /** @var array<int, array<string, mixed>|null> Each post's latest import, once read; null when it has none. */
    private array $loaded = [];

    public function __construct(
        private readonly RecordRepository $records,
        private readonly SettingsStore $settings
    ) {
    }

    /**
     * `admin_init` (which admin-ajax.php runs too, before it renders a row after Quick Edit): the column, on the lists
     * of the post types the settings name.
     */
    public function hook(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        foreach ($this->settings->lastImportColumns() as $type) {
            add_filter("manage_{$type}_posts_columns", [$this, 'columns']);
            add_action("manage_{$type}_posts_custom_column", [$this, 'cell'], 10, 2);
        }
    }

    /**
     * The list's columns with "Last import" before the date, or last without one.
     *
     * @param  array<string, string> $columns
     * @return array<string, string>
     */
    public function columns(array $columns): array
    {
        $label = __('Last import', 'flux-importer');
        $out = [];
        foreach ($columns as $name => $title) {
            if ('date' === $name) {
                $out[self::COLUMN] = $label;
            }
            $out[$name] = $title;
        }
        $out[self::COLUMN] ??= $label;

        return $out;
    }

    public function cell(string $column, int $postId): void
    {
        if (self::COLUMN !== $column) {
            return;
        }
        $info = $this->info($postId);
        if (null === $info) {
            // A dash, with what it stands for said to screen readers only.
            printf(
                '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>',
                esc_html__('Not imported', 'flux-importer'),
            );
            return;
        }
        printf(
            '<span title="%s">%s</span>',
            esc_attr(ImportMetaBox::importedLine($info)),
            sprintf(
                esc_html(
                    /* translators: 1: when the last run handled the post, such as "Today 10:14 UTC", 2: its outcome. */
                    __('%1$s · %2$s', 'flux-importer'),
                ),
                esc_html(ImportMetaBox::when($info['at'], time())),
                ImportMetaBox::statusHtml($info['status']), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped.
            ),
        );
    }

    /**
     * The post's latest import, read with the posts of its page that aren't read yet; null when Flux doesn't own it.
     *
     * @return array{jobId: int, kind: string, status: string, at: string, key: ?string, templateId: string,
     *     template: ?string, origin: string, schedule: ?string, sourceKind: string, sourceRef: string}|null
     */
    private function info(int $postId): ?array
    {
        if (! array_key_exists($postId, $this->loaded)) {
            $batch = $this->batch($postId);
            $owned = array_values(array_filter($batch, [ImportMetaBox::class, 'owned']));
            $found = [] === $owned ? [] : $this->records->latestForEntities('post', $owned);
            foreach ($batch as $id) {
                $this->loaded[$id] = $found[$id] ?? null;
            }
        }

        /** @var array{jobId: int, kind: string, status: string, at: string, key: ?string, templateId: string, template: ?string, origin: string, schedule: ?string, sourceKind: string, sourceRef: string}|null */
        return $this->loaded[$postId];
    }

    /**
     * The post and the posts the list shows after it that aren't read yet, up to `BATCH`, with their meta loaded.
     *
     * The list's own query or rendering has loaded the meta of the posts on the page (a flat list's query loads it; a
     * hierarchical list, whose query holds only ids and parents, loads it for the rows it shows). Then only those are
     * asked about, which costs no query for the meta. Rows rendered where nothing loaded it, such as Quick Edit's, load
     * the meta of the post and the ones after it at once.
     *
     * @return list<int>
     */
    private function batch(int $postId): array
    {
        $ids = self::shown();
        $at = array_search($postId, $ids, true);
        $batch = [$postId];
        foreach (false === $at ? [] : array_slice($ids, $at + 1) as $id) {
            if (count($batch) >= self::BATCH) {
                break;
            }
            if (! array_key_exists($id, $this->loaded)) {
                $batch[] = $id;
            }
        }
        if (false !== wp_cache_get($postId, 'post_meta')) {
            return array_values(array_filter(
                $batch,
                static fn (int $id): bool => $id === $postId || false !== wp_cache_get($id, 'post_meta'),
            ));
        }
        update_meta_cache('post', $batch);

        return $batch;
    }

    /**
     * The ids of the list's posts in the order it shows them. A hierarchical list (core's `_display_rows_hierarchical`)
     * shows each top-level page followed by its subpages, then the subpages whose parent isn't in the list; a search
     * shows them as its query found them.
     *
     * @return list<int>
     */
    private static function shown(): array
    {
        global $wp_query;
        $listed = $wp_query instanceof \WP_Query;
        $posts = $listed && is_array($wp_query->posts) ? $wp_query->posts : [];
        $top = [];
        $children = [];
        $tree = $listed && ! $wp_query->is_search();
        foreach ($posts as $post) {
            $fields = is_object($post) ? get_object_vars($post) : ['ID' => $post];
            if (! is_numeric($fields['ID'] ?? null)) {
                continue;
            }
            $id = (int) $fields['ID'];
            $parent = $post instanceof WP_Post || ! $tree ? 0 : (int) ($fields['post_parent'] ?? 0);
            if ($parent > 0 && $parent !== $id) {
                $children[$parent][] = $id;
            } else {
                $top[] = $id;
            }
        }
        $out = [];
        $walk = static function (int $id) use (&$walk, &$out, &$children): void {
            $out[] = $id;
            $under = $children[$id] ?? [];
            unset($children[$id]);
            foreach ($under as $child) {
                $walk($child);
            }
        };
        foreach ($top as $id) {
            $walk($id);
        }
        foreach ($children as $orphans) {
            array_push($out, ...$orphans);
        }

        return $out;
    }
}
