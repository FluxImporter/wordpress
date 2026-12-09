<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Api;

use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/owners/entries` (Task 24c fix round 1): whether an owner already owns entries of a target, which
 * the wizard's Owner field asks before a template's owner changes.
 */
final class OwnersApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    public function test_an_owner_owns_the_posts_stamped_with_it_in_that_post_type_only(): void
    {
        $post = wp_insert_post(['post_title' => 'Lamp', 'post_status' => 'draft', 'post_type' => 'post']);
        self::assertIsInt($post);
        update_post_meta($post, Migrator::META_OWNER, 'shop-feed');

        self::assertTrue($this->owned(['owner' => 'shop-feed', 'entity' => 'post', 'postType' => 'post']));
        self::assertFalse($this->owned(['owner' => 'shop-feed', 'entity' => 'post', 'postType' => 'page']));
        self::assertFalse($this->owned(['owner' => 'other-feed', 'entity' => 'post', 'postType' => 'post']));

        // A trashed entry is still the owner's: a rollback or the missing phase may bring it back.
        wp_trash_post($post);
        self::assertTrue($this->owned(['owner' => 'shop-feed', 'entity' => 'post', 'postType' => 'post']));
    }

    public function test_terms_and_users(): void
    {
        $term = wp_insert_term('Lighting ' . wp_rand(), 'category');
        self::assertIsArray($term);
        update_term_meta((int) $term['term_id'], Migrator::META_OWNER, 'cat-feed');
        self::assertTrue($this->owned(['owner' => 'cat-feed', 'entity' => 'term', 'taxonomy' => 'category']));
        self::assertFalse($this->owned(['owner' => 'cat-feed', 'entity' => 'term', 'taxonomy' => 'post_tag']));

        $user = wp_insert_user([
            'user_login' => 'flux-owned-' . wp_generate_password(6, false),
            'user_pass' => wp_generate_password(),
            'role' => 'subscriber',
        ]);
        self::assertIsInt($user);
        self::assertFalse($this->owned(['owner' => 'team-feed', 'entity' => 'user']));
        update_user_meta($user, Migrator::META_OWNER, 'team-feed');
        self::assertTrue($this->owned(['owner' => 'team-feed', 'entity' => 'user']));
    }

    public function test_a_malformed_owner_or_target_is_refused(): void
    {
        foreach (
            [
                [['entity' => 'post', 'postType' => 'post'], 'invalid_owner'],
                [['owner' => 'has space', 'entity' => 'post', 'postType' => 'post'], 'invalid_owner'],
                [['owner' => str_repeat('a', 101), 'entity' => 'user'], 'invalid_owner'],
                [['owner' => 'shop', 'entity' => 'post'], 'invalid_target'],
                [['owner' => 'shop', 'entity' => 'term', 'taxonomy' => 'Bad Name'], 'invalid_target'],
                [['owner' => 'shop', 'entity' => 'comment'], 'invalid_target'],
            ] as [$query, $code]
        ) {
            $answer = $this->call($query);
            self::assertSame(400, $answer->get_status(), (string) wp_json_encode($query));
            self::assertSame($code, $answer->get_data()['code']);
        }
    }

    public function test_it_needs_the_capability(): void
    {
        $editor = wp_insert_user([
            'user_login' => 'flux-editor-' . wp_generate_password(6, false),
            'user_pass' => wp_generate_password(),
            'role' => 'editor',
        ]);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        self::assertSame(403, $this->call(['owner' => 'shop', 'entity' => 'user'])->get_status());
        wp_set_current_user(0);
        self::assertSame(401, $this->call(['owner' => 'shop', 'entity' => 'user'])->get_status());
    }

    /**
     * @param array<string, string> $query
     */
    private function owned(array $query): bool
    {
        $answer = $this->call($query);
        self::assertSame(200, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        self::assertSame($query['owner'], $answer->get_data()['owner']);

        return $answer->get_data()['owned'];
    }

    /**
     * @param array<string, string> $query
     */
    private function call(array $query): WP_REST_Response
    {
        $request = new WP_REST_Request('GET', '/flux-importer/v1/owners/entries');
        $request->set_query_params($query);

        return rest_ensure_response(rest_do_request($request));
    }
}
