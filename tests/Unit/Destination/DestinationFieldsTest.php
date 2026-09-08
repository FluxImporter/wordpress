<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationFields;
use PHPUnit\Framework\TestCase;

final class DestinationFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_taxonomies'] = [
            ['name' => 'category', 'label' => 'Categories', 'public' => true, 'object_type' => ['post']],
            ['name' => 'post_tag', 'label' => 'Tags', 'public' => true, 'object_type' => ['post']],
            ['name' => 'secret_tax', 'label' => 'Secret', 'public' => false, 'object_type' => ['post']],
            ['name' => 'product_cat', 'label' => 'Product categories', 'public' => true, 'object_type' => ['product']],
        ];
    }

    public function test_core_fields_per_entity(): void
    {
        $fields = new DestinationFields();

        self::assertSame(
            ['post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_name'],
            $fields->coreFields('post'),
        );
        self::assertSame(
            ['user_login', 'user_email', 'user_pass', 'user_url', 'user_registered', 'display_name'],
            $fields->coreFields('user'),
        );
        self::assertSame(['term_name', 'term_slug', 'term_description'], $fields->coreFields('term'));
        self::assertSame([], $fields->coreFields('comment'));
    }

    public function test_taxonomies_for_a_post_type_are_public_ones_registered_on_it(): void
    {
        $fields = new DestinationFields();

        self::assertSame(['category', 'post_tag'], $fields->taxonomiesFor('post', 'post'));
        self::assertSame(['product_cat'], $fields->taxonomiesFor('post', 'product'));
        self::assertSame([], $fields->taxonomiesFor('post', ''));
        self::assertSame([], $fields->taxonomiesFor('term', 'post'));
        self::assertSame([], $fields->taxonomiesFor('user', 'post'));
    }

    public function test_is_allowed(): void
    {
        $fields = new DestinationFields();
        $taxonomies = ['category', 'post_tag'];

        self::assertTrue($fields->isAllowed('post_title', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('meta_sku', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('meta_price_2', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('tax_category', 'post', $taxonomies));
        self::assertTrue($fields->isAllowed('user_email', 'user', []));
        self::assertTrue($fields->isAllowed('meta_nickname', 'user', []));
        self::assertTrue($fields->isAllowed('term_name', 'term', []));

        self::assertFalse($fields->isAllowed('post_titles', 'post', $taxonomies), 'a near miss is not a key');
        self::assertFalse($fields->isAllowed('meta_', 'post', $taxonomies), 'a meta key must be non-empty');
        self::assertFalse($fields->isAllowed('meta_Bad-Key', 'post', $taxonomies), 'meta keys are lowercase snake');
        self::assertFalse($fields->isAllowed("meta_sku\n", 'post', $taxonomies), 'no trailing newline');
        self::assertFalse($fields->isAllowed('tax_secret_tax', 'post', $taxonomies), 'only allowed taxonomies');
        self::assertFalse($fields->isAllowed('tax_category', 'user', []), 'users have no taxonomies');
        self::assertFalse($fields->isAllowed('user_email', 'post', $taxonomies), 'wrong entity');
        self::assertFalse($fields->isAllowed('', 'post', $taxonomies));
        self::assertFalse($fields->isAllowed('post_title', 'comment', []), 'unknown entity');
    }
}
