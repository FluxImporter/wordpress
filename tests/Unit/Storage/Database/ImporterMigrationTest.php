<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Database;

use FluxImporter\Storage\Database\ImporterMigration;
use FluxImporter\Template\TemplateValidator;
use PHPUnit\Framework\TestCase;

/**
 * The importer conversion (spec §3): every column, source setting and mapping rule lands in the template or a note.
 */
final class ImporterMigrationTest extends TestCase
{
    private const ID = '6f1c2a54-8a0e-4b5f-9c51-0e3f1d2b7a11';

    public function test_a_csv_post_importer_becomes_a_valid_template(): void
    {
        $out = ImporterMigration::convert(self::row([
            'source_type'   => 'file',
            'source_config' => ['file_type' => 'csv', 'file_id' => 12, 'delimiter' => ';'],
            'post_type'     => 'book',
            'field_mapping' => [
                'unique_fields' => ['isbn'],
                'title_source'  => 'title',
                'summary'       => 'post_excerpt',
                'price'         => 'meta_price',
                'genres'        => 'tax_genre',
                'handle'        => 'post_name',
                'filters'       => [['field' => 'status', 'operator' => 'equals', 'value' => 'live']],
                'importer_id'   => self::ID,
            ],
        ]));

        self::assertSame([
            'version'    => 1,
            'source'     => [
                'format' => 'csv',
                'filter' => '(($type(status) = "null" ? "" : $type(status) = "boolean" ? (status ? "1" : "") : '
                    . 'status & "") = "live")',
            ],
            'target'     => ['entity' => 'post', 'postType' => 'book'],
            'key'        => ['from' => 'isbn'],
            'slug'       => ['from' => 'handle'],
            'fields'     => [
                'post_excerpt' => ['type' => 'text', 'from' => 'summary'],
                'meta:price'   => ['type' => 'text', 'from' => 'price'],
                'post_title'   => ['type' => 'text', 'from' => 'title'],
            ],
            'taxonomies' => ['genre' => ['from' => 'genres', 'match' => 'label', 'create' => true]],
            'rules'      => ['owner' => self::ID],
        ], $out['template']);
        self::assertSame(';', $out['delimiter']);
        self::assertFalse($out['filterRewriteNeeded']);
        self::assertSame(
            ['delimiter', 'file', 'terms_split', 'slug_rule', 'filter_difference'],
            array_column($out['notes'], 'code'),
        );
        self::assertSame([], (new TemplateValidator(null, []))->validate($out['template']));
    }

    public function test_transforms_become_expressions_with_notes(): void
    {
        $out = ImporterMigration::convert(self::row([
            'field_mapping' => [
                'unique_field' => 'id',
                'a'            => ['field' => 'post_title', 'transform' => 'trim'],
                'b'            => ['field' => 'meta_lower', 'transform' => 'lowercase'],
                'c'            => ['field' => 'menu_order', 'transform' => 'intval'],
                'd'            => ['field' => 'meta_n', 'transform' => 'absint'],
                'e'            => ['field' => 'meta_flag', 'transform' => 'to_bool'],
                'f'            => ['field' => 'post_content', 'transform' => 'strip_tags'],
                'g'            => ['field' => 'meta_custom', 'transform' => 'my_transform'],
            ],
        ]));
        $fields = $out['template']['fields'];

        self::assertSame(['type' => 'text', 'expr' => '$trim(a)'], $fields['post_title']);
        self::assertSame(['type' => 'text', 'expr' => '$lowercase(b)'], $fields['meta:lower']);
        self::assertSame('number', $fields['meta:n']['type']);
        self::assertSame(['type' => 'boolean', 'from' => 'e'], $fields['meta:flag']);
        self::assertSame(['type' => 'text', 'from' => 'f'], $fields['post_content']);
        self::assertSame(['type' => 'text', 'from' => 'g'], $fields['meta:custom']);
        self::assertArrayNotHasKey('menu_order', $fields, 'menu_order has no post_ prefix, so the rewrite never wrote it');
        self::assertSame([], (new TemplateValidator(null, []))->validate($out['template']));
        self::assertCount(2, array_filter($out['notes'], static fn (array $n): bool => 'transform_dropped' === $n['code']));
    }

    public function test_content_template_becomes_an_expression(): void
    {
        $out = ImporterMigration::convert(self::row([
            'field_mapping' => [
                'unique_field'     => 'id',
                'title_source'     => 'name',
                'content_template' => 'Price: {{ price.amount }} "{{name}}"',
            ],
        ]));

        self::assertSame(
            ['type' => 'text', 'expr' => '"Price: " & price.amount & " \"" & name & "\""'],
            $out['template']['fields']['post_content'],
        );
    }

    public function test_regex_filter_needs_a_rewrite_and_keeps_no_filter(): void
    {
        $out = ImporterMigration::convert(self::row([
            'field_mapping' => [
                'unique_field' => 'id',
                'title_source' => 'name',
                'filters'      => [['field' => 'sku', 'operator' => 'regex', 'value' => '/^A/']],
            ],
        ]));

        self::assertTrue($out['filterRewriteNeeded']);
        self::assertArrayNotHasKey('filter', $out['template']['source']);
        self::assertSame('filter_rewrite_needed', $out['notes'][0]['code']);
    }

    public function test_api_xml_users_and_terms(): void
    {
        $api = ImporterMigration::convert(self::row([
            'source_type'   => 'api',
            'source_config' => ['url' => 'https://x.test/feed', 'data_path' => 'data.items', 'headers' => []],
            'field_mapping' => ['unique_fields' => ['a', 'b'], 'title_source' => 'name'],
        ]));
        self::assertSame(['format' => 'json', 'records' => 'data.items'], $api['template']['source']);
        self::assertSame(['expr' => 'a & \'|\' & b'], $api['template']['key']);
        self::assertSame(['url_source', 'composite_key'], array_column($api['notes'], 'code'));

        $xml = ImporterMigration::convert(self::row([
            'source_type'   => 'file',
            'source_config' => ['file_type' => 'xml', 'recordPath' => '/catalog/book', 'colour' => 'red'],
            'field_mapping' => ['unique_field' => 'meta.isbn', 'title_source' => 'title'],
        ]));
        self::assertSame(['format' => 'xml', 'records' => 'catalog/book'], $xml['template']['source']);
        self::assertSame(['from' => 'meta/isbn'], $xml['template']['key']);
        self::assertSame('unknown_setting', $xml['notes'][0]['code']);

        $deep = ImporterMigration::convert(self::row([
            'source_type'   => 'xml',
            'source_config' => ['recordPath' => '//item'],
            'field_mapping' => ['unique_field' => 'id', 'title_source' => 'title'],
        ]));
        self::assertArrayNotHasKey('records', $deep['template']['source']);
        self::assertSame('records_not_converted', $deep['notes'][0]['code']);

        $users = ImporterMigration::convert(self::row([
            'entity_type'   => 'user',
            'field_mapping' => [
                'unique_field' => 'email',
                'email'        => 'user_email',
                'login'        => 'user_login',
                'nick'         => 'user_nicename',
                'joined'       => 'user_registered',
                'name'         => 'display_name',
            ],
        ]));
        self::assertSame(['entity' => 'user'], $users['template']['target']);
        self::assertSame(['user_email', 'user_login'], array_keys($users['template']['fields']));
        self::assertSame(['from' => 'nick'], $users['template']['slug']);
        self::assertSame(2, count(array_filter($users['notes'], static fn (array $n): bool => 'rule_not_converted' === $n['code'])));

        $terms = ImporterMigration::convert(self::row([
            'entity_type'   => 'term',
            'settings'      => ['taxonomy' => 'genre'],
            'field_mapping' => [
                'unique_field' => 'id',
                'title_source' => 'label',
                'about'        => 'term_description',
                'up'           => 'term_parent',
                'handle'       => 'term_slug',
            ],
        ]));
        self::assertSame(['entity' => 'term', 'taxonomy' => 'genre'], $terms['template']['target']);
        self::assertSame(['description', 'parent', 'name'], array_keys($terms['template']['fields']));
        self::assertSame(['from' => 'handle'], $terms['template']['slug']);
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function row(array $row): array
    {
        return $row + [
            'id'            => self::ID,
            'name'          => 'Books',
            'description'   => '',
            'source_type'   => 'file',
            'source_config' => ['file_type' => 'csv'],
            'field_mapping' => [],
            'post_type'     => 'post',
            'entity_type'   => 'post',
            'unique_field'  => null,
            'status'        => 'published',
            'settings'      => null,
        ];
    }
}
