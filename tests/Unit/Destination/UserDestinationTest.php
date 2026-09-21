<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\UserDestination;
use PHPUnit\Framework\TestCase;
use WP_Error;

final class UserDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_insert_user_override'] = null;
        $GLOBALS['wp_test_update_user_override'] = null;
        $GLOBALS['wp_test_filters'] = [];
    }

    private function payload(array $overrides = []): DestinationPayload
    {
        $defaults = [
            'compositeIdentity' => 'sku=u1',
            'importerId'        => 'imp-1',
            'title'             => 'Alice',
            'content'           => 'Bio line',
            'coreFields'        => ['user_login' => 'alice', 'user_email' => 'a@example.com'],
            'meta'              => [],
            'taxAssignments'    => [],
            'entityHint'        => '',
            'identityValues'    => ['sku' => 'u1'],
        ];
        return new DestinationPayload(...array_merge($defaults, $overrides));
    }

    public function test_get_metadata(): void
    {
        $d = new UserDestination();
        self::assertSame('user', $d->getId());
        self::assertSame('User', $d->getLabel());
        self::assertSame('user', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_create_inserts_new_user_with_identity_meta(): void
    {
        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(1, $result->postId);
        self::assertSame('alice', $GLOBALS['wp_test_users'][1]['user_login']);
        self::assertSame('Alice', $GLOBALS['wp_test_users'][1]['display_name']);
        self::assertSame('Bio line', $GLOBALS['wp_test_usermeta'][1]['description']);
        self::assertSame('imp-1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_IMPORTER_ID]);
        self::assertSame('sku=u1', $GLOBALS['wp_test_usermeta'][1][PostDestination::META_UNIQUE_VALUE]);
    }

    public function test_update_path_when_identity_already_exists(): void
    {
        $GLOBALS['wp_test_users'][7] = ['ID' => 7, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_usermeta'][7] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 7;

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(7, $result->postId);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][7]['user_email']);
    }

    public function test_no_match_with_different_importer_id_inserts_new(): void
    {
        $GLOBALS['wp_test_users'][3] = ['ID' => 3, 'user_login' => 'bob'];
        $GLOBALS['wp_test_usermeta'][3] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 3;

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('created', $result->status);
        self::assertSame(4, $result->postId);
    }

    public function test_role_in_core_fields_flows_through(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'a@example.com', 'role' => 'editor'],
        ]));

        self::assertSame('editor', $GLOBALS['wp_test_users'][$result->postId]['role']);
    }

    public function test_wp_insert_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_insert_user_override'] = new WP_Error('user_login_required', 'login required');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('login required', $result->error);
    }

    public function test_wp_update_user_error_returns_failed_result(): void
    {
        $GLOBALS['wp_test_users'][9] = ['ID' => 9, 'user_login' => 'alice'];
        $GLOBALS['wp_test_usermeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 9;
        $GLOBALS['wp_test_update_user_override'] = new WP_Error('bad_update', 'broken');

        $result = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $result->status);
        self::assertSame('broken', $result->error);
    }

    public function test_meta_keys_persist_through_create(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'meta' => ['external_id' => 'EX-1', 'department' => 'Sales'],
        ]));

        self::assertSame('EX-1', $GLOBALS['wp_test_usermeta'][$result->postId]['external_id']);
        self::assertSame('Sales', $GLOBALS['wp_test_usermeta'][$result->postId]['department']);
    }

    public function test_tax_assignments_are_ignored_silently(): void
    {
        $result = (new UserDestination())->upsert($this->payload([
            'taxAssignments' => ['category' => [1, 2]],
        ]));

        self::assertSame('created', $result->status);
        // No fatal, no warning surfaced.
        self::assertSame([], $result->warnings);
    }

    public function test_a_core_id_cannot_redirect_a_create_onto_an_unrelated_user(): void
    {
        // Real wp_insert_user() treats a non-empty ID as an update of that user, and user 1
        // is conventionally the site administrator -- so an ID reaching the create branch
        // rewrites the admin account and then has this importer's identity meta stamped onto
        // it. Only a mapped_data listener can put an ID in the core bucket.
        $GLOBALS['wp_test_users'][1] = ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com'];
        $GLOBALS['wp_test_user_id_seq'] = 1;

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['ID' => 1, 'user_login' => 'alice', 'user_email' => 'a@example.com'],
        ]));

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('admin', $GLOBALS['wp_test_users'][1]['user_login']);
        self::assertSame('admin@example.com', $GLOBALS['wp_test_users'][1]['user_email']);
        self::assertSame(
            [],
            $GLOBALS['wp_test_usermeta'][1] ?? [],
            'the administrator must not be bound to this importer',
        );
    }

    public function test_a_core_id_cannot_redirect_an_update_onto_an_unrelated_user(): void
    {
        // The update branch assigns ID after the merge, so core already wins there.
        $GLOBALS['wp_test_users'][1] = ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com'];
        $GLOBALS['wp_test_users'][7] = ['ID' => 7, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_usermeta'][7] = [
            PostDestination::META_IMPORTER_ID  => 'imp-1',
            PostDestination::META_UNIQUE_VALUE => 'sku=u1',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 7;

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['ID' => 1, 'user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(7, $result->postId);
        self::assertSame('admin@example.com', $GLOBALS['wp_test_users'][1]['user_email']);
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

        (new UserDestination())->upsert($this->payload());

        // Users carry no post type -- and no payload field carries one either, since
        // ProcessImportEndpoint always resolves a user run's entity hint to ''. UserDestination
        // supplies its own entity type as a literal instead of forwarding that raw hint, so a
        // listener always sees the real string 'user', never an empty placeholder. The value
        // and field are decoded the same way as for a post: bare, not 'sku=u1' and the shared
        // _flux_unique_value meta key.
        self::assertSame([null, 'u1', 'sku', 'user'], $captured);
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

        (new UserDestination())->upsert($this->payload([
            'compositeIdentity' => "sku=u1\x1fregion=eu",
            'identityValues'    => ['sku' => 'u1', 'region' => 'eu'],
        ]));

        self::assertSame(["sku=u1\x1fregion=eu", 'sku,region'], $captured);
    }

    public function test_a_listener_keyed_on_the_bare_value_resolves_the_user(): void
    {
        $GLOBALS['wp_test_users'][9] = ['ID' => 9, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_user_id_seq'] = 9;
        add_filter(
            'flux_importer/find_existing_post',
            static fn (?int $postId, mixed $value): ?int => 'u1' === $value ? 9 : $postId,
            10,
            4,
        );

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][9]['user_email']);
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_find_existing_post_filter_id_redirects_run_to_update_path(): void
    {
        // A user the core meta_query would not find (different importer id) -- the shape
        // of a WooCommerce-SKU lookup resolving one the identity meta pair never covered.
        $GLOBALS['wp_test_users'][9] = ['ID' => 9, 'user_login' => 'alice', 'user_email' => 'old@example.com'];
        $GLOBALS['wp_test_usermeta'][9] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=other',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 9;
        add_filter('flux_importer/find_existing_post', static fn (): int => 9, 10, 4);

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $result->status);
        self::assertSame(9, $result->postId);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][9]['user_email']);
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_find_existing_post_filter_null_forces_create_despite_core_match(): void
    {
        $first = (new UserDestination())->upsert($this->payload());
        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        $second = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'bob', 'user_email' => 'bob@example.com'],
        ]));

        self::assertSame('created', $second->status);
        self::assertNotSame($first->postId, $second->postId);
        self::assertSame('alice', $GLOBALS['wp_test_users'][$first->postId]['user_login']);
        self::assertSame('bob', $GLOBALS['wp_test_users'][$second->postId]['user_login']);
    }

    public function test_find_existing_post_filter_malformed_return_keeps_the_core_match(): void
    {
        $first = (new UserDestination())->upsert($this->payload());
        // An object is not a safe id and must never reach wp_update_user()'s ID argument --
        // but the id the core query found must survive, or the same identity creates a
        // second account on every run.
        add_filter('flux_importer/find_existing_post', static fn (): object => new \stdClass(), 10, 4);

        $second = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'alice', 'user_email' => 'new@example.com'],
        ]));

        self::assertSame('updated', $second->status);
        self::assertSame($first->postId, $second->postId);
        self::assertCount(1, $GLOBALS['wp_test_users']);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][$first->postId]['user_email']);
    }

    public function test_find_existing_post_filter_boolean_return_does_not_match_an_unrelated_user(): void
    {
        // The regression this guards: (int) true === 1, so a boolean-returning listener would
        // otherwise silently redirect this create onto whatever real user happens to own id 1
        // -- conventionally a site's administrator account.
        $GLOBALS['wp_test_users'][1] = ['ID' => 1, 'user_login' => 'admin', 'user_email' => 'admin@example.com'];
        $GLOBALS['wp_test_usermeta'][1] = [
            PostDestination::META_IMPORTER_ID  => 'other-importer',
            PostDestination::META_UNIQUE_VALUE => 'sku=other',
        ];
        $GLOBALS['wp_test_user_id_seq'] = 1;
        add_filter('flux_importer/find_existing_post', static fn (): bool => true, 10, 4);

        $result = (new UserDestination())->upsert($this->payload([
            'coreFields' => ['user_login' => 'bob', 'user_email' => 'bob@example.com'],
        ]));

        self::assertSame('created', $result->status);
        self::assertNotSame(1, $result->postId);
        self::assertSame('admin', $GLOBALS['wp_test_users'][1]['user_login']);
    }

    public function test_find_existing_post_filter_non_positive_return_is_treated_as_not_found(): void
    {
        // A distinct login and email per iteration. This loop used to reuse one of each and
        // assert `created` three times over -- a call real WordPress refuses twice, and which
        // only passed because the stub enforced no uniqueness. Iterations two and three were
        // therefore asserting nothing about the filter's answer at all.
        foreach ([0, -5, 'not-a-number'] as $index => $bogus) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $bogus, 10, 4);

            $result = (new UserDestination())->upsert($this->payload([
                'coreFields' => [
                    'user_login' => 'carol' . (string) $index,
                    'user_email' => 'carol' . (string) $index . '@example.com',
                ],
            ]));

            self::assertSame('created', $result->status, 'answer: ' . var_export($bogus, true));
        }

        self::assertCount(3, $GLOBALS['wp_test_users']);
    }

    public function test_a_forced_create_onto_an_existing_login_fails_the_record(): void
    {
        // find_existing_post makes "force a create for an entity that already exists" a
        // first-class extension capability, and for users that is an error on a real site:
        // wp_insert_user() answers WP_Error('existing_user_login'). The record fails, loudly,
        // rather than quietly doing something else to the account that already holds it.
        $first = (new UserDestination())->upsert($this->payload());
        self::assertSame('created', $first->status);

        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        $second = (new UserDestination())->upsert($this->payload());

        self::assertSame('failed', $second->status);
        self::assertSame('Sorry, that username already exists!', $second->error);
        self::assertCount(1, $GLOBALS['wp_test_users']);
        self::assertSame('alice', $GLOBALS['wp_test_users'][$first->postId]['user_login']);
    }
}
