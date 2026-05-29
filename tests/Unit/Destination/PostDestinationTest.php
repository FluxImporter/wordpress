<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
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
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: 'Body',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('created', $result->status);
        self::assertNotNull($result->postId);
        self::assertSame('Hello', $GLOBALS['wp_test_posts'][$result->postId]['post_title']);
        self::assertSame('Body', $GLOBALS['wp_test_posts'][$result->postId]['post_content']);
    }

    public function test_default_post_status_is_publish(): void
    {
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('publish', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_explicit_core_post_status_is_respected(): void
    {
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: ['post_status' => 'draft'],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('draft', $GLOBALS['wp_test_posts'][$result->postId]['post_status']);
    }

    public function test_writes_identity_meta_keys(): void
    {
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('imp-1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_importer_id']);
        self::assertSame('sku=A1', $GLOBALS['wp_test_postmeta'][$result->postId]['_flux_unique_value']);
    }

    public function test_writes_meta_bucket(): void
    {
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1', 'price' => 9.99],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('A1', $GLOBALS['wp_test_postmeta'][$result->postId]['sku']);
        self::assertSame(9.99, $GLOBALS['wp_test_postmeta'][$result->postId]['price']);
    }

    public function test_assigns_terms(): void
    {
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: ['category' => ['News']],
            entityHint: 'post',
        ));
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['category']);
    }

    public function test_updates_existing_post_matched_by_identity(): void
    {
        $first = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Old Title',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        $second = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$second->postId]['post_title']);
    }

    public function test_returns_failed_when_insert_returns_wp_error(): void
    {
        $GLOBALS['wp_test_insert_override'] = new WP_Error('boom', 'something exploded');
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('failed', $result->status);
        self::assertSame('something exploded', $result->error);
    }

    public function test_returns_failed_when_update_returns_wp_error(): void
    {
        $first = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Old',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        $GLOBALS['wp_test_update_override'] = new WP_Error('boom', 'update failed');
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: [],
            entityHint: 'post',
        ));
        self::assertSame('failed', $result->status);
        self::assertSame('update failed', $result->error);
    }

    public function test_records_warning_when_term_assignment_returns_wp_error(): void
    {
        $GLOBALS['wp_test_set_terms_override'] = new WP_Error('tax', 'tax failed');
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: ['sku' => 'A1'],
            taxAssignments: ['category' => ['News']],
            entityHint: 'post',
        ));
        self::assertSame('created', $result->status);
        self::assertContains('tax_assignment_failed:category:tax failed', $result->warnings);
    }

    public function test_get_id_returns_post(): void
    {
        self::assertSame('post', (new PostDestination())->getId());
    }

    public function test_get_label_returns_translated_string(): void
    {
        self::assertSame('Post', (new PostDestination())->getLabel());
    }

    public function test_get_entity_type_returns_post(): void
    {
        self::assertSame('post', (new PostDestination())->getEntityType());
    }

    public function test_get_priority_returns_default_hundred(): void
    {
        self::assertSame(100, (new PostDestination())->getPriority());
    }
}
