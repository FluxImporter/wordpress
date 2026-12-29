<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\PublishWarnings;
use PHPUnit\Framework\TestCase;

/**
 * The publish warning's texts and rules (connectors.md §2.18.5, D43, D50, D72).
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
        self::assertSame(
            ['wordpress', 'shopify', 'woocommerce', 'sanity', 'strapi', 'ghost', 'contentful', 'notion'],
            PublishWarnings::KINDS,
        );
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
            ['sanity', PublishWarnings::DRAFT_MODE, null],
            ['strapi', PublishWarnings::DRAFT_MODE, null],
            ['ghost', PublishWarnings::DRAFT_MODE, null],
            ['contentful', PublishWarnings::DRAFT_MODE, null],
            ['notion', PublishWarnings::DRAFT_MODE, null],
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

    public function test_each_draft_mode_text_is_d72_s_verbatim(): void
    {
        $text = static fn (string $kind): string => PublishWarnings::GUARDS[$kind][PublishWarnings::DRAFT_MODE]['text'];
        self::assertSame(
            'This job publishes Sanity documents read with drafts. Drafts and unpublished changes at the source can be '
            . 'published here. Keep publish off, or read published documents only.',
            $text('sanity'),
        );
        self::assertSame(
            'This job publishes Strapi entries read as drafts. Drafts and unpublished changes at the source can be '
            . 'published here. Keep publish off, or read published entries only.',
            $text('strapi'),
        );
        self::assertSame(
            'This job publishes Ghost posts read with drafts and scheduled posts. Drafts and scheduled posts at the '
            . 'source can be published here. Keep publish off, or read published posts only.',
            $text('ghost'),
        );
        self::assertSame(
            'This job publishes Contentful entries read through the Preview API. Drafts and unpublished changes at the '
            . 'source can be published here. Keep publish off, or read entries through the Delivery API.',
            $text('contentful'),
        );
        self::assertSame(
            'This job publishes Notion pages read with archived pages. Archived pages at the source can be published '
            . 'here. Keep publish off, or leave archived pages out.',
            $text('notion'),
        );
    }

    public function test_a_source_in_a_draft_mode_is_looked_up_by_the_mode_and_otherwise_by_its_resource(): void
    {
        $drafts = PublishWarnings::DRAFT_MODE;
        self::assertSame($drafts, PublishWarnings::guardKeyOf('sanity', ['perspective' => 'drafts']));
        self::assertSame($drafts, PublishWarnings::guardKeyOf('strapi', ['status' => 'draft']));
        self::assertSame($drafts, PublishWarnings::guardKeyOf('ghost', ['status' => 'all', 'resource' => 'posts']));
        self::assertSame($drafts, PublishWarnings::guardKeyOf('contentful', ['api' => 'preview']));
        self::assertSame($drafts, PublishWarnings::guardKeyOf('notion', ['archived' => true]));

        // The published modes, a mode left out, and a value of another type read published content only.
        self::assertSame('products', PublishWarnings::guardKeyOf('sanity', ['perspective' => 'published']));
        self::assertSame('products', PublishWarnings::guardKeyOf('sanity', []));
        self::assertSame('products', PublishWarnings::guardKeyOf('sanity', null));
        self::assertSame('posts', PublishWarnings::guardKeyOf('ghost', ['status' => 'published', 'resource' => 'posts']));
        self::assertSame('products', PublishWarnings::guardKeyOf('contentful', ['api' => 'delivery']));
        self::assertSame('products', PublishWarnings::guardKeyOf('notion', ['archived' => false]));
        self::assertSame('products', PublishWarnings::guardKeyOf('notion', ['archived' => 'true']));
        // Another kind's mode key means nothing.
        self::assertSame('products', PublishWarnings::guardKeyOf('strapi', ['status' => 'all']));
        self::assertSame('articles', PublishWarnings::guardKeyOf('shopify', ['status' => 'draft', 'resource' => 'articles']));

        // Every draft mode's kind can warn, and has a guard for the mode.
        foreach (array_keys(PublishWarnings::DRAFT_MODES) as $kind) {
            self::assertContains($kind, PublishWarnings::KINDS);
            self::assertArrayHasKey($drafts, PublishWarnings::GUARDS[$kind]);
        }
        self::assertNotNull(PublishWarnings::guardOf('sanity', $drafts));
        self::assertNull(PublishWarnings::guardOf('sanity', 'products'));
        self::assertNull(PublishWarnings::guardOf('ghost', 'posts'));
        self::assertNull(PublishWarnings::guardOf('mysql', $drafts));
    }

    public function test_a_draft_mode_has_no_filter_so_no_template_filter_hides_its_warning(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $text = PublishWarnings::GUARDS['sanity'][PublishWarnings::DRAFT_MODE]['text'];
        $template = static fn (?string $filter): array => [
            'source' => ['format' => 'jsonl'] + (null === $filter ? [] : ['filter' => $filter]),
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'rules'  => ['missing' => ['action' => 'unpublish']],
        ];
        $forJob = static fn (string $id, array $t, bool $publish = true): ?string => PublishWarnings::forJob(
            $id,
            $t,
            $publish,
            true,
            'sanity',
            PublishWarnings::DRAFT_MODE,
        );

        // An inline template, with no filter and so no record, that unpublishes what goes missing: still warned.
        self::assertSame($text, $forJob('', $template(null)));
        self::assertSame($text, $forJob('t-inline', $template(null)));

        // A filter the wizard inserted for another guard, recorded and unedited, is no guard here.
        $wordpress = PublishWarnings::GUARDS['wordpress']['*']['filter'];
        PublishWarnings::save('t-guarded', $template($wordpress), ['insertedFilter' => $wordpress]);
        self::assertTrue(PublishWarnings::of('t-guarded', $template($wordpress))['filterInserted']);
        self::assertSame($text, $forJob('t-guarded', $template($wordpress)));

        // Only publish off or a dismissal silences it.
        self::assertNull($forJob('t-inline', $template(null), false));
        PublishWarnings::save('t-inline', $template(null), ['dismissed' => true]);
        self::assertNull($forJob('t-inline', $template(null)));
        $GLOBALS['wp_test_options'] = [];
    }

    public function test_an_empty_guard_is_carried_by_no_filter(): void
    {
        self::assertFalse(PublishWarnings::carries('', ''));
        self::assertFalse(PublishWarnings::carries('(a = 1) and ', ''));
    }
}
