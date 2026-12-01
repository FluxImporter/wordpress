<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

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

    /** @var list<int> */
    private array $posts = [];

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ($this->posts as $id) {
            wp_delete_post($id, true);
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}fluximporter_templates WHERE id IN (%s, %s)",
            self::BOOKS,
            self::REGEX,
        ));
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}fluximporter_importers");
        update_option(Migrator::OPTION_NAME, Migrator::TEMPLATES_VERSION);
        parent::tearDown();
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
}
