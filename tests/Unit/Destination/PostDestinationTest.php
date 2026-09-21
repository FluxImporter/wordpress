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
        $GLOBALS['wp_test_filters'] = [];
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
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
            identityValues: ['sku' => 'A1'],
        ));
        self::assertSame('created', $result->status);
        self::assertContains('tax_assignment_failed:category:tax failed', $result->warnings);
    }

    public function test_numeric_string_taxonomy_key_is_cast_to_string(): void
    {
        // PHP converts a numeric-string array key back to int; the test stub declares
        // wp_set_object_terms(string $taxonomy) so, under strict_types, an uncast int key
        // throws a TypeError here even though nothing is wrong with the taxonomy name.
        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: ['123' => ['News']],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('created', $result->status);
        self::assertSame(['News'], $GLOBALS['wp_test_terms'][$result->postId]['123']);
    }

    public function test_find_existing_post_filter_receives_arguments_in_order(): void
    {
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, string $field, string $postType) use (&$captured): ?int {
                $captured = [$postId, $value, $field, $postType];

                return $postId;
            },
            10,
            4,
        );

        $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        // The bare value and the bare field name, not 'sku=A1' and the _flux_unique_value
        // meta key: §19.4's worked example for this hook is wc_get_product_id_by_sku($value),
        // which can only be called with the SKU itself.
        self::assertSame([null, 'A1', 'sku', 'post'], $captured);
    }

    public function test_find_existing_post_filter_receives_the_composite_for_a_multi_field_identity(): void
    {
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, string $field) use (&$captured): ?int {
                $captured = [$value, $field];

                return $postId;
            },
            10,
            4,
        );

        $this->destination->upsert(new DestinationPayload(
            compositeIdentity: "sku=A1\x1fregion=eu",
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1', 'region' => 'eu'],
        ));

        self::assertSame(["sku=A1\x1fregion=eu", 'sku,region'], $captured);
    }

    public function test_a_listener_keyed_on_the_bare_value_resolves_the_entity(): void
    {
        // The filter still resolves an entity in the single-field shape: a lookup that only
        // ever knew the raw SKU now finds the post the core identity query cannot see.
        $GLOBALS['wp_test_posts'][9] = [
            'ID' => 9,
            'post_title' => 'Old Title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 9;
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $postId, mixed $value): ?int => 'A1' === $value ? 9 : $postId,
            10,
            4,
        );

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_a_listener_keyed_on_the_composite_resolves_a_multi_field_identity(): void
    {
        $GLOBALS['wp_test_posts'][9] = [
            'ID' => 9,
            'post_title' => 'Old Title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 9;
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $postId, mixed $value): ?int => "sku=A1\x1fregion=eu" === $value ? 9 : $postId,
            10,
            4,
        );

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: "sku=A1\x1fregion=eu",
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1', 'region' => 'eu'],
        ));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_find_existing_post_filter_id_redirects_run_to_update_path(): void
    {
        // A post the core meta_query would not find (different importer id), the way a
        // WooCommerce-SKU lookup would resolve one the identity meta pair never covered.
        $GLOBALS['wp_test_posts'][9] = [
            'ID' => 9,
            'post_title' => 'Old Title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_postmeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=other',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 9;
        add_filter('flux_importer/find_existing_post', static fn (): int => 9, 10, 4);

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][9]['post_title']);
        // No new post was created to satisfy the run; the seeded row was reused in place.
        self::assertCount(1, $GLOBALS['wp_test_posts']);
    }

    public function test_find_existing_post_filter_null_forces_create_despite_core_match(): void
    {
        $first = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Old Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));
        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        $second = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('created', $second->status);
        self::assertNotSame($first->postId, $second->postId);
        self::assertSame('Old Title', $GLOBALS['wp_test_posts'][$first->postId]['post_title']);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$second->postId]['post_title']);
    }

    public function test_find_existing_post_filter_malformed_return_keeps_the_core_match(): void
    {
        $first = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Old Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));
        // An object is not a safe id and must never reach wp_update_post()'s ID argument.
        // But discarding the id the core query genuinely found turned this run into a
        // duplicate -- and would have done so on every run afterwards, silently. The
        // malformed answer is ignored; the core match is not.
        add_filter('flux_importer/find_existing_post', static fn (): object => new \stdClass(), 10, 4);

        $second = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_posts']);
        self::assertSame('New Title', $GLOBALS['wp_test_posts'][$first->postId]['post_title']);
    }

    public function test_find_existing_post_filter_numeric_string_return_is_cast_and_used(): void
    {
        $GLOBALS['wp_test_posts'][4] = [
            'ID' => 4,
            'post_title' => 'Old Title',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_postmeta'][4] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=other',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 4;
        add_filter('flux_importer/find_existing_post', static fn (): string => '4', 10, 4);

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('updated', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_find_existing_post_filter_boolean_return_does_not_match_an_unrelated_post(): void
    {
        // The regression this guards: (int) true === 1, so a boolean-returning listener (an
        // ordinary "did I find one?" habit -- `return (bool) $product_id;`, or a forgotten
        // `->ID`) would otherwise silently redirect this create onto whatever real post
        // happens to own id 1, overwriting an unrelated entity with no warning.
        $GLOBALS['wp_test_posts'][1] = [
            'ID' => 1,
            'post_title' => 'Unrelated Post',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_postmeta'][1] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=other',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 1;
        add_filter('flux_importer/find_existing_post', static fn (): bool => true, 10, 4);

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'New Title',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('Unrelated Post', $GLOBALS['wp_test_posts'][1]['post_title']);
    }

    public function test_find_existing_post_filter_non_positive_return_is_treated_as_not_found(): void
    {
        foreach ([0, -5, 'not-a-number'] as $bogus) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $bogus, 10, 4);

            $result = $this->destination->upsert(new DestinationPayload(
                compositeIdentity: 'sku=A1',
                importerId: 'imp-1',
                title: 'New Title',
                content: '',
                coreFields: [],
                meta: [],
                taxAssignments: [],
                entityHint: 'post',
                identityValues: ['sku' => 'A1'],
            ));

            self::assertSame('created', $result->status);
        }
    }

    public function test_a_core_id_cannot_redirect_a_create_onto_an_unrelated_post(): void
    {
        // Real wp_insert_post() treats a non-empty ID as an update, so an ID reaching the
        // create branch does not create anything -- it overwrites whatever post owns that id
        // and then has this importer's identity meta stamped onto it, binding a stranger's
        // post to this importer for every future run. Only a mapped_data listener can put an
        // ID in the core bucket (walkRules only emits post_-prefixed keys), which is exactly
        // why this is the extension surface's problem and not the mapping step's.
        $GLOBALS['wp_test_posts'][7] = [
            'ID' => 7,
            'post_title' => 'Unrelated Post',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 7;

        $result = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Hijack',
            content: '',
            coreFields: ['ID' => 7],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('created', $result->status);
        self::assertNotSame(7, $result->postId);
        self::assertSame('Unrelated Post', $GLOBALS['wp_test_posts'][7]['post_title']);
        self::assertSame(
            [],
            $GLOBALS['wp_test_postmeta'][7] ?? [],
            'the unrelated post must not be bound to this importer',
        );
    }

    public function test_a_core_id_cannot_redirect_an_update_onto_an_unrelated_post(): void
    {
        // The update branch assigns ID after the merge, so core already wins there. Pinned
        // because the inconsistency between the two branches is what hid the create hazard.
        $GLOBALS['wp_test_posts'][7] = [
            'ID' => 7,
            'post_title' => 'Unrelated Post',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $GLOBALS['wp_test_post_id_seq'] = 7;
        $first = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Ours',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        $second = $this->destination->upsert(new DestinationPayload(
            compositeIdentity: 'sku=A1',
            importerId: 'imp-1',
            title: 'Ours, updated',
            content: '',
            coreFields: ['ID' => 7],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'A1'],
        ));

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertSame('Unrelated Post', $GLOBALS['wp_test_posts'][7]['post_title']);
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
