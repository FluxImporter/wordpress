<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\EntitySnapshot;
use FluxImporter\Template\Template;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * What the journal keeps of an entity and how it is put back (spec R2, R5, R7): the template's meta keys and
 * taxonomies, per-part fingerprints, exact text past kses, a passed schedule left as a draft, a missing term left out.
 */
final class EntitySnapshotTest extends TestCase
{
    public function test_scope_is_the_template_s_meta_keys_and_taxonomies(): void
    {
        $template = Template::fromValidated([
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
                'acf:colour' => ['type' => 'text', 'from' => 'colour'],
            ],
            'taxonomies' => ['category' => ['from' => 'cat']],
        ]);

        self::assertSame([
            'core' => ['post_title', 'post_status', 'post_name'],
            'meta' => [
                '_flux_importer_key',
                '_flux_importer_id',
                '_flux_importer_fp',
                '_flux_importer_owner_source',
                '_flux_importer_job',
                '_flux_importer_written',
                '_flux_importer_missing',
                '_flux_importer_parent',
                'price',
                'colour',
                '_colour',
            ],
            'acf' => [],
            'taxonomies' => ['category'],
            'unjournaled' => [],
        ], EntitySnapshot::scope($template, []), 'only the core fields it writes, and the status and slug');

        $users = Template::fromValidated([
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_pass' => ['type' => 'text', 'from' => 'pass'],
                'role' => ['type' => 'text', 'from' => 'role'],
                'first_name' => ['type' => 'text', 'from' => 'first'],
            ],
        ]);
        self::assertSame(['first_name', 'roles'], EntitySnapshot::scope($users, [])['core']);
    }

    public function test_acf_sub_fields_are_journalled_and_put_back(): void
    {
        $template = Template::fromValidated([
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'acf:rows' => ['type' => 'json', 'from' => 'rows'],
                'acf:box' => ['type' => 'json', 'from' => 'box'],
                'acf:colour' => ['type' => 'text', 'from' => 'colour'],
            ],
        ]);
        $types = ['rows' => 'repeater', 'box' => 'group', 'colour' => 'text'];
        $scope = EntitySnapshot::scope($template, [], static fn (string $name): ?string => $types[$name] ?? null);
        self::assertSame(['rows' => 'repeater', 'box' => 'group'], $scope['acf']);

        $post = (int) wp_insert_post(['post_title' => 'Shelf', 'post_status' => 'publish']);
        $before = [
            'rows' => '2', '_rows' => 'field_r', 'rows_0_sub' => 'a', '_rows_0_sub' => 'field_s',
            'rows_1_sub' => 'b', '_rows_1_sub' => 'field_s', 'box' => '', '_box' => 'field_b',
            'box_inner' => 'x', '_box_inner' => 'field_i', 'rows_note' => 'not a sub-field', 'rowsy' => 'nor this',
        ];
        foreach ($before as $key => $value) {
            add_post_meta($post, $key, $value);
        }
        $prior = (array) EntitySnapshot::read('post', $post, $scope);
        self::assertArrayHasKey('_rows_1_sub', $prior['meta']);
        self::assertArrayHasKey('box_inner', $prior['meta']);
        self::assertArrayNotHasKey('rows_note', $prior['meta'], 'a repeater\'s rows are numbered');
        self::assertArrayNotHasKey('rowsy', $prior['meta']);

        // The import grows the repeater to three rows and changes the group.
        update_post_meta($post, 'rows', '3');
        update_post_meta($post, 'rows_0_sub', 'A');
        add_post_meta($post, 'rows_2_sub', 'c');
        add_post_meta($post, '_rows_2_sub', 'field_s');
        update_post_meta($post, 'box_inner', 'y');
        $now = (array) EntitySnapshot::read('post', $post, $scope);
        self::assertContains('meta.rows_2_sub', EntitySnapshot::changedParts(
            EntitySnapshot::fingerprints($prior),
            EntitySnapshot::fingerprints($now),
        ), 'a sub-field row added since is a change');

        EntitySnapshot::restore('post', $post, $now, $prior);

        wp_cache_flush();
        foreach ($before as $key => $value) {
            self::assertSame([$value], get_post_meta($post, $key), $key);
        }
        self::assertSame([], get_post_meta($post, 'rows_2_sub'), 'the row the import added goes');
        self::assertSame([], get_post_meta($post, '_rows_2_sub'));
    }

    public function test_fingerprints_tell_which_part_changed(): void
    {
        $post = (int) wp_insert_post(['post_title' => 'Lamp', 'post_status' => 'publish']);
        add_post_meta($post, 'price', '12');
        $scope = ['meta' => ['price', '_flux_importer_fp'], 'taxonomies' => ['category']];
        $before = EntitySnapshot::fingerprints((array) EntitySnapshot::read('post', $post, $scope));

        update_post_meta($post, '_flux_importer_fp', 'refreshed');
        self::assertSame([], EntitySnapshot::changedParts(
            $before,
            EntitySnapshot::fingerprints((array) EntitySnapshot::read('post', $post, $scope)),
        ), 'a refreshed fingerprint is no change');

        update_post_meta($post, 'price', '13');
        self::assertSame(['meta.price'], EntitySnapshot::changedParts(
            $before,
            EntitySnapshot::fingerprints((array) EntitySnapshot::read('post', $post, $scope)),
        ));
    }

    public function test_restore_puts_text_back_past_kses_and_a_passed_schedule_as_a_draft(): void
    {
        $post = (int) wp_insert_post(['post_title' => 'Lamp', 'post_content' => 'now', 'post_status' => 'publish']);
        $scope = ['meta' => [], 'taxonomies' => ['category']];
        $prior = (array) EntitySnapshot::read('post', $post, $scope);
        $prior['core']['post_content'] = '<iframe src="https://example.test/"></iframe><p onclick="x()">kept</p>';
        $prior['core']['post_status'] = 'future';
        $prior['core']['post_date_gmt'] = '2020-01-01 00:00:00';
        $prior['core']['post_date'] = '2020-01-01 00:00:00';
        $prior['terms']['category'] = [999999];
        $author = (int) wp_insert_user(['user_login' => 'snap-' . wp_rand(), 'user_pass' => 'x', 'role' => 'author']);
        wp_set_current_user($author);
        kses_init_filters();
        try {
            $now = (array) EntitySnapshot::read('post', $post, $scope);
            $warnings = EntitySnapshot::restore('post', $post, $now, $prior);
        } finally {
            kses_remove_filters();
            wp_set_current_user(0);
        }

        clean_post_cache($post);
        self::assertSame($prior['core']['post_content'], get_post($post)->post_content, 'the text comes back exactly');
        self::assertSame('draft', get_post_status($post));
        self::assertSame(
            ['rollback_link_missing', 'rollback_schedule_passed'],
            array_column($warnings, 'code'),
        );
        self::assertNotContains(999999, wp_get_object_terms($post, 'category', ['fields' => 'ids']));
    }
}
