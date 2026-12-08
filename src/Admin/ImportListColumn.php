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
        $info = ImportMetaBox::owned($postId) ? $this->info($postId) : null;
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
            esc_html(sprintf(
                /* translators: 1: when the last run handled the post, such as "Today 10:14 UTC", 2: its outcome. */
                __('%1$s · %2$s', 'flux-importer'),
                ImportMetaBox::when($info['at'], time()),
                ImportMetaBox::status($info['status']),
            )),
        );
    }

    /**
     * The post's latest import, read with the posts of its page that aren't read yet.
     *
     * @return array{jobId: int, kind: string, status: string, at: string, key: ?string, templateId: string,
     *     template: ?string, origin: string, schedule: ?string, sourceKind: string, sourceRef: string}|null
     */
    private function info(int $postId): ?array
    {
        if (! array_key_exists($postId, $this->loaded)) {
            $batch = $this->batch($postId);
            $found = $this->records->latestForEntities('post', $batch);
            foreach ($batch as $id) {
                $this->loaded[$id] = $found[$id] ?? null;
            }
        }

        /** @var array{jobId: int, kind: string, status: string, at: string, key: ?string, templateId: string, template: ?string, origin: string, schedule: ?string, sourceKind: string, sourceRef: string}|null */
        return $this->loaded[$postId];
    }

    /**
     * The post and the posts of the list's page after it that aren't read yet: on a flat list, those Flux owns (their
     * meta came with the list's query). A hierarchical list's query holds every page as an id and a parent, with no
     * meta, so the next ones are asked about as they are.
     *
     * @return list<int>
     */
    private function batch(int $postId): array
    {
        global $wp_query;
        $posts = $wp_query instanceof \WP_Query && is_array($wp_query->posts) ? $wp_query->posts : [];
        $ids = [];
        $flat = true;
        foreach ($posts as $post) {
            $id = is_object($post) ? (get_object_vars($post)['ID'] ?? null) : $post;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
                $flat = $flat && $post instanceof WP_Post;
            }
        }
        $at = array_search($postId, $ids, true);
        $batch = [$postId];
        foreach (false === $at ? [] : array_slice($ids, $at + 1) as $id) {
            if (count($batch) >= self::BATCH) {
                break;
            }
            if (! array_key_exists($id, $this->loaded) && (! $flat || ImportMetaBox::owned($id))) {
                $batch[] = $id;
            }
        }

        return $batch;
    }
}
