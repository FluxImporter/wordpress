<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\PublishWarnings;
use PHPUnit\Framework\TestCase;

/**
 * The publish warning's texts and rules (connectors.md §2.18.5, D43, D50).
 */
final class PublishWarningsTest extends TestCase
{
    public function test_the_text_is_the_contract_s_verbatim(): void
    {
        self::assertSame(
            "This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, "
            . "can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map "
            . 'the status to draft).',
            PublishWarnings::TEXT,
        );
    }

    public function test_a_job_publishes_through_its_status_mapping_or_else_its_option(): void
    {
        $post = ['target' => ['entity' => 'post', 'postType' => 'post']];
        $status = static fn (array $m): array => $post + ['fields' => ['post_status' => $m]];

        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'from' => 'status']), false));
        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'expr' => "a ? 'draft' : status"]), false));
        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'expr' => "'publish'"]), false));
        self::assertFalse(PublishWarnings::publishes($status(['type' => 'text', 'expr' => " 'draft' "]), true));
        self::assertTrue(PublishWarnings::publishes($post, true));
        self::assertFalse(PublishWarnings::publishes($post, false));
        self::assertTrue(PublishWarnings::publishes($post + ['publishAt' => ['from' => 'at']], false));
        self::assertFalse(PublishWarnings::publishes(['target' => ['entity' => 'term', 'taxonomy' => 'tag']], true));
    }

    public function test_the_store_kinds_join_wordpress_with_a_guard_per_resource(): void
    {
        self::assertSame(['wordpress', 'shopify', 'woocommerce'], PublishWarnings::KINDS);
        $filters = [];
        foreach (PublishWarnings::GUARDS as $kind => $byResource) {
            foreach ($byResource as $resource => $guard) {
                $filters[] = [$kind, $resource, $guard['filter']];
            }
        }
        self::assertSame([
            ['wordpress', '*', "status = 'publish' and protected = false"],
            ['shopify', 'products', "status = 'ACTIVE'"],
            ['shopify', 'articles', 'isPublished = true'],
            ['shopify', 'pages', 'isPublished = true'],
            ['woocommerce', 'products', "status = 'publish'"],
        ], $filters);
    }

    public function test_each_store_text_is_d50_s_verbatim(): void
    {
        $advice = "Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to "
            . 'draft).';
        self::assertSame($advice, PublishWarnings::ADVICE);
        self::assertSame(PublishWarnings::TEXT, PublishWarnings::GUARDS['wordpress']['*']['text']);
        self::assertSame(
            "This job publishes Shopify products. Products that aren't active at the source, now or later, can be "
            . 'published here. ' . $advice,
            PublishWarnings::GUARDS['shopify']['products']['text'],
        );
        self::assertSame(
            'This job publishes Shopify articles. Articles that are hidden at the source, now or later, can be '
            . 'published here. ' . $advice,
            PublishWarnings::GUARDS['shopify']['articles']['text'],
        );
        self::assertSame(
            'This job publishes Shopify pages. Pages that are hidden at the source, now or later, can be published '
            . 'here. ' . $advice,
            PublishWarnings::GUARDS['shopify']['pages']['text'],
        );
        self::assertSame(
            'This job publishes WooCommerce products. Products that are private, drafts or pending at the source, now '
            . 'or later, can be published here. ' . $advice,
            PublishWarnings::GUARDS['woocommerce']['products']['text'],
        );
    }

    public function test_a_source_s_guard_is_found_by_kind_and_resource(): void
    {
        self::assertSame('products', PublishWarnings::resourceOf([]));
        self::assertSame('products', PublishWarnings::resourceOf(null));
        self::assertSame('products', PublishWarnings::resourceOf(['resource' => 3]));
        self::assertSame('articles', PublishWarnings::resourceOf(['resource' => 'articles']));

        $filter = static fn (string $kind, string $resource): ?string
            => PublishWarnings::guardOf($kind, $resource)['filter'] ?? null;
        self::assertSame("status = 'publish' and protected = false", $filter('wordpress', 'products'));
        self::assertSame("status = 'ACTIVE'", $filter('shopify', 'products'));
        self::assertSame('isPublished = true', $filter('shopify', 'articles'));
        self::assertSame('isPublished = true', $filter('shopify', 'pages'));
        self::assertSame("status = 'publish'", $filter('woocommerce', 'products'));
        // Collections and categories have no status at the source: no filter, no warning.
        self::assertNull(PublishWarnings::guardOf('shopify', 'collections'));
        self::assertNull(PublishWarnings::guardOf('woocommerce', 'categories'));
        self::assertNull(PublishWarnings::guardOf('ghost', 'products'));
    }

    public function test_a_filter_carries_its_guard_alone_or_after_a_kept_filter(): void
    {
        $active = "status = 'ACTIVE'";
        self::assertTrue(PublishWarnings::carries($active, $active));
        self::assertTrue(PublishWarnings::carries("(vendor = 'Acme') and status = 'ACTIVE'", $active));
        self::assertFalse(PublishWarnings::carries('isPublished = true', $active));
        self::assertFalse(PublishWarnings::carries("status = 'ACTIVE' or true", $active));
        self::assertFalse(PublishWarnings::carries(null, $active));
    }
}
