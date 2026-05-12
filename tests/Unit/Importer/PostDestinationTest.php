<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Importer\PostDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class PostDestinationTest extends TestCase
{
    private PostDestination $destination;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_update_override'] = null;
        $GLOBALS['wp_test_set_terms_override'] = null;
        $this->destination = new PostDestination();
    }

    public function test_creates_post_when_no_match_exists(): void
    {
        $result = $this->destination->upsert(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: 'Body',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            postType: 'post',
        );
        self::assertSame('created', $result->status);
        self::assertNotNull($result->postId);
        self::assertSame('Hello', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('Body', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_default_post_status_is_publish(): void
    {
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        self::assertSame('publish', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_explicit_core_post_status_is_respected(): void
    {
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            ['post_status' => 'draft'],
            ['sku' => 'A1'],
            [],
            'post'
        );
        self::assertSame('draft', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_writes_identity_meta_keys(): void
    {
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            [],
            [],
            'post'
        );
        self::assertSame('imp-1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_importer_id']);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_writes_meta_bucket(): void
    {
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            ['sku' => 'A1', 'price' => 9.99],
            [],
            'post'
        );
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame(9.99, $GLOBALS['wp_test_postmeta'][$result->postId]['price']);
    }

    public function test_assigns_terms(): void
    {
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            ['sku' => 'A1'],
            ['category' => ['News']],
            'post'
        );
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_updates_existing_post_matched_by_identity(): void
    {
        $first = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Old Title',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        $second = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'New Title',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$second->postId]['post_title']);
    }

    public function test_returns_failed_when_insert_returns_wp_error(): void
    {
        $GLOBALS['wp_test_insert_override'] = new WP_Error('boom', 'something exploded');
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        self::assertSame('failed', $result->status);
        self::assertSame('something exploded', $result->error);
    }

    public function test_returns_failed_when_update_returns_wp_error(): void
    {
        $first = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Old',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        $GLOBALS['wp_test_update_override'] = new WP_Error('boom', 'update failed');
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'New',
            '',
            [],
            ['sku' => 'A1'],
            [],
            'post'
        );
        self::assertSame('failed', $result->status);
        self::assertSame('update failed', $result->error);
    }

    public function test_records_warning_when_term_assignment_returns_wp_error(): void
    {
        $GLOBALS['wp_test_set_terms_override'] = new WP_Error('tax', 'tax failed');
        $result = $this->destination->upsert(
            'sku=A1',
            'imp-1',
            'Hello',
            '',
            [],
            ['sku' => 'A1'],
            ['category' => ['News']],
            'post'
        );
        self::assertSame('created', $result->status);
        self::assertContains('tax_assignment_failed:category:tax failed', $result->warnings);
    }
}
