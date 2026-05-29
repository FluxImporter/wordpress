<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\TermDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class TermDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        $GLOBALS['wp_test_insert_term_override'] = null;
        $GLOBALS['wp_test_update_term_override'] = null;
    }

    private function payload(array $overrides = []): DestinationPayload
    {
        $defaults = [
            'compositeIdentity' => 'slug=fiction',
            'importerId'        => 'imp-1',
            'title'             => 'Fiction',
            'content'           => 'Fiction books',
            'coreFields'        => [],
            'meta'              => [],
            'taxAssignments'    => [],
            'entityHint'        => 'category',
        ];
        return new DestinationPayload(...array_merge($defaults, $overrides));
    }

    public function test_get_metadata(): void
    {
        $d = new TermDestination();
        self::assertSame('term', $d->getId());
        self::assertSame('Term', $d->getLabel());
        self::assertSame('term', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_create_inserts_new_term_with_identity_meta(): void
    {
        $result = (new TermDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(1, $result->postId);
        self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][1]['name']);
        self::assertSame('category', $GLOBALS['wp_test_term_store'][1]['taxonomy']);
        self::assertSame('Fiction books', $GLOBALS['wp_test_term_store'][1]['description']);
        self::assertSame('imp-1', $GLOBALS['wp_test_termmeta'][1][PostDestination::META_IMPORTER_ID]);
        self::assertSame('slug=fiction', $GLOBALS['wp_test_termmeta'][1][PostDestination::META_UNIQUE_VALUE]);
    }

    public function test_empty_entity_hint_returns_taxonomy_required(): void
    {
        $result = (new TermDestination())->upsert($this->payload(['entityHint' => '']));

        self::assertSame('failed', $result->status);
        self::assertSame('taxonomy_required', $result->error);
    }

    public function test_update_path_when_identity_already_exists(): void
    {
        $GLOBALS['wp_test_term_store'][4] = ['term_id' => 4, 'name' => 'Old name', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_termmeta'][4] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'slug=fiction',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 4;

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['slug' => 'fiction', 'description' => 'Updated'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(4, $result->postId);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][4]['description']);
    }

    public function test_no_match_with_different_taxonomy_inserts_new(): void
    {
        // Identical importer id + unique value, but stored in a different taxonomy.
        $GLOBALS['wp_test_term_store'][3] = ['term_id' => 3, 'name' => 'Fiction', 'taxonomy' => 'genre'];
        $GLOBALS['wp_test_termmeta'][3] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'slug=fiction',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 3;

        $result = (new TermDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_core_field_description_wins_over_content_fallback(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'content'    => 'fallback content',
            'coreFields' => ['description' => 'authoritative description'],
        ]));

        self::assertSame('authoritative description', $GLOBALS['wp_test_term_store'][$result->postId]['description']);
    }

    public function test_slug_and_parent_pass_through_from_core(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['slug' => 'fiction-genre', 'parent' => 9],
        ]));

        self::assertSame('fiction-genre', $GLOBALS['wp_test_term_store'][$result->postId]['slug']);
        self::assertSame(9, $GLOBALS['wp_test_term_store'][$result->postId]['parent']);
    }

    public function test_wp_insert_term_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_insert_term_override'] = new WP_Error('empty_term_name', 'name required');

        $result = (new TermDestination())->upsert($this->payload(['title' => '']));

        self::assertSame('failed', $result->status);
        self::assertSame('name required', $result->error);
    }

    public function test_meta_persists_on_create(): void
    {
        $result = (new TermDestination())->upsert($this->payload([
            'meta' => ['icon' => 'book', 'color' => 'blue'],
        ]));

        self::assertSame('book', $GLOBALS['wp_test_termmeta'][$result->postId]['icon']);
        self::assertSame('blue', $GLOBALS['wp_test_termmeta'][$result->postId]['color']);
    }
}
