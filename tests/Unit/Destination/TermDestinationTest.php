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
        $GLOBALS['wp_test_filters'] = [];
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
            'identityValues'    => ['slug' => 'fiction'],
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

    public function test_a_core_id_never_reaches_a_term_update(): void
    {
        // The update leg the create test below cannot cover. An identity-matched term exists,
        // so upsert() takes the update branch; a listener's ID must not move that write onto
        // term 1. wp_update_term() takes its id positionally, so the allow-list is belt and
        // braces here -- which is exactly why it is worth a test rather than an assumption.
        $GLOBALS['wp_test_term_store'][1] = ['term_id' => 1, 'name' => 'Unrelated', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_term_store'][4] = ['term_id' => 4, 'name' => 'Ours', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_termmeta'][4] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'slug=fiction',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 4;

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['ID' => 1, 'term_id' => 1, 'description' => 'Updated'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(4, $result->postId);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][4]['description']);
        self::assertSame('Unrelated', $GLOBALS['wp_test_term_store'][1]['name']);
        // The seeded row has no description; had the update landed on term 1 it would.
        self::assertArrayNotHasKey('description', $GLOBALS['wp_test_term_store'][1]);
        self::assertSame(
            [],
            $GLOBALS['wp_test_termmeta'][1] ?? [],
            'the unrelated term must not be bound to this importer',
        );
    }

    public function test_a_core_id_never_reaches_a_term_create(): void
    {
        // TermDestination is the one destination that allow-lists its core fields rather than
        // merging them wholesale, so an ID a mapped_data listener plants is dropped before it
        // can reach wp_insert_term(). Pinned because that allow-list is the only thing making
        // this destination safe, and it is a one-line change away from not being.
        $GLOBALS['wp_test_term_store'][1] = ['term_id' => 1, 'name' => 'Unrelated', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_term_id_seq'] = 1;

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['ID' => 1, 'term_id' => 1, 'description' => 'Ours'],
        ]));

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('Unrelated', $GLOBALS['wp_test_term_store'][1]['name']);
        self::assertSame(
            [],
            $GLOBALS['wp_test_termmeta'][1] ?? [],
            'the unrelated term must not be bound to this importer',
        );
        // The load-bearing pair: description is allow-listed and arrives, ID and term_id are
        // not and are gone. Widen the allow-list to pass core fields through wholesale and
        // these two assertions disagree, which is the only warning this destination gets --
        // wp_insert_term() takes no id argument, so nothing downstream would complain.
        self::assertSame('Ours', $GLOBALS['wp_test_term_store'][$result->postId]['description']);
        self::assertArrayNotHasKey('ID', $GLOBALS['wp_test_term_store'][$result->postId]);
        self::assertSame($result->postId, $GLOBALS['wp_test_term_store'][$result->postId]['term_id']);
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

        (new TermDestination())->upsert($this->payload());

        // For a term the entity hint is the taxonomy, so that is what reaches the arg
        // named $postType -- §3.4: the name reads post-shaped but applies to all three.
        // The value and field are decoded the same way as for a post and a user.
        self::assertSame([null, 'fiction', 'slug', 'category'], $captured);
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

        (new TermDestination())->upsert($this->payload([
            'compositeIdentity' => "slug=fiction\x1flang=en",
            'identityValues'    => ['slug' => 'fiction', 'lang' => 'en'],
        ]));

        self::assertSame(["slug=fiction\x1flang=en", 'slug,lang'], $captured);
    }

    public function test_a_listener_keyed_on_the_bare_value_resolves_the_term(): void
    {
        $GLOBALS['wp_test_term_store'][9] = ['term_id' => 9, 'name' => 'Old name', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_term_id_seq'] = 9;
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $postId, mixed $value): ?int => 'fiction' === $value ? 9 : $postId,
            10,
            4,
        );

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['description' => 'Updated'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][9]['description']);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
    }

    public function test_find_existing_post_filter_id_redirects_run_to_update_path(): void
    {
        // A term the core meta_query would not find (different importer id) -- the shape
        // of a WooCommerce-SKU lookup resolving one the identity meta pair never covered.
        $GLOBALS['wp_test_term_store'][9] = ['term_id' => 9, 'name' => 'Old name', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_termmeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'slug=other',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 9;
        add_filter('flux_importer/find_existing_post', static fn (): int => 9, 10, 4);

        $result = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['description' => 'Updated'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][9]['description']);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
    }

    public function test_find_existing_post_filter_null_forces_create_despite_core_match(): void
    {
        $first = (new TermDestination())->upsert($this->payload());
        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        $second = (new TermDestination())->upsert($this->payload(['title' => 'Fiction Again']));

        self::assertSame('created', $second->status);
        self::assertNotSame($first->postId, $second->postId);
        self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][$first->postId]['name']);
        self::assertSame('Fiction Again', $GLOBALS['wp_test_term_store'][$second->postId]['name']);
    }

    public function test_find_existing_post_filter_malformed_return_keeps_the_core_match(): void
    {
        $first = (new TermDestination())->upsert($this->payload());
        // An object is not a safe id and must never reach wp_update_term()'s term id
        // argument -- but the id the core query found must survive, or the same identity
        // creates a second term on every run.
        add_filter('flux_importer/find_existing_post', static fn (): object => new \stdClass(), 10, 4);

        $second = (new TermDestination())->upsert($this->payload([
            'coreFields' => ['description' => 'Updated'],
        ]));

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
        self::assertSame('Updated', $GLOBALS['wp_test_term_store'][$first->postId]['description']);
    }

    public function test_find_existing_post_filter_boolean_return_does_not_match_an_unrelated_term(): void
    {
        // The regression this guards: (int) true === 1, so a boolean-returning listener would
        // otherwise silently redirect this create onto whatever real term happens to own id 1.
        $GLOBALS['wp_test_term_store'][1] = ['term_id' => 1, 'name' => 'Unrelated', 'taxonomy' => 'category'];
        $GLOBALS['wp_test_termmeta'][1] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'slug=other',
        ];
        $GLOBALS['wp_test_term_id_seq'] = 1;
        add_filter('flux_importer/find_existing_post', static fn (): bool => true, 10, 4);

        $result = (new TermDestination())->upsert($this->payload(['title' => 'Fiction Again']));

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('Unrelated', $GLOBALS['wp_test_term_store'][1]['name']);
    }

    public function test_find_existing_post_filter_non_positive_return_is_treated_as_not_found(): void
    {
        // A distinct name per iteration. This loop used to reuse one and assert `created`
        // three times over -- a call real WordPress refuses twice with term_exists, and which
        // only passed because the stub enforced no uniqueness.
        foreach ([0, -5, 'not-a-number'] as $index => $bogus) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $bogus, 10, 4);

            $result = (new TermDestination())->upsert($this->payload([
                'title' => 'Fiction Again ' . (string) $index,
            ]));

            self::assertSame('created', $result->status, 'answer: ' . var_export($bogus, true));
        }

        self::assertCount(3, $GLOBALS['wp_test_term_store']);
    }

    public function test_a_forced_create_onto_an_existing_term_name_fails_the_record(): void
    {
        // The users case's twin: forcing a create for a term that already exists in this
        // taxonomy is an error on a real site -- wp_insert_term() answers
        // WP_Error('term_exists') -- so the record fails rather than silently doing
        // something else to the term that already holds the name.
        $first = (new TermDestination())->upsert($this->payload());
        self::assertSame('created', $first->status);

        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        $second = (new TermDestination())->upsert($this->payload());

        self::assertSame('failed', $second->status);
        // The parent-flavoured message, not the taxonomy-flavoured one: `category` is
        // hierarchical, and TermDestination passes get_error_message() straight into the
        // failed result, so this exact sentence is what lands in the user's run log.
        self::assertSame('A term with the name provided already exists with this parent.', $second->error);
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
        self::assertSame('Fiction', $GLOBALS['wp_test_term_store'][$first->postId]['name']);
    }

    public function test_taxonomy_literally_named_term_can_be_imported(): void
    {
        // Reverts a Task 2 regression: normalising an empty entity hint to the destination's
        // own entity type ('term') made the guard below also refuse a *real* taxonomy that
        // happens to be named 'term'. The guard now refuses only '', so this succeeds.
        $result = (new TermDestination())->upsert($this->payload(['entityHint' => 'term']));

        self::assertSame('created', $result->status);
        self::assertSame('term', $GLOBALS['wp_test_term_store'][$result->postId]['taxonomy']);
    }
}
