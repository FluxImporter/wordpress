<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Pins tests/wp-functions.php's entity stubs against the real WordPress functions they stand
 * in for.
 *
 * The harness is not covered by any gate -- phpcs and phpstan both read src/ only -- and six
 * tests on this branch turned out to pass for the wrong reason, two of them purely because
 * these stubs enforced nothing that WordPress enforces. A stub that is more permissive than
 * the real function does not make a test lenient, it makes it blind: the assertion still
 * passes, and the thing it names goes unexamined. These tests exist so the next divergence
 * is caught here rather than on a live site.
 *
 * Every behaviour below is read off WordPress itself, and where the stub departs from it the
 * test says so in as many words rather than implying fidelity it does not have:
 *
 * - `wp-includes/post.php` — wp_insert_post's `if ( ! empty( $postarr['ID'] ) )` branch.
 * - `wp-includes/user.php:2270` — `existing_user_login`, guarded by `! $update`.
 * - `wp-includes/user.php:2344-2349` — `existing_user_email`, which is *not* simply
 *   `! $update`: it also fires on an update whose address is changing.
 * - `wp-includes/taxonomy.php` — wp_insert_term's `term_exists`, both returns nested inside
 *   `if ( $name_match )`, the case-insensitive name loop, the parent-scoped `get_terms()`
 *   call, the two messages at :2567 and its else arm, and wp_unique_term_slug().
 *
 * An earlier version of this file pinned a slug-only collision as refused. WordPress does
 * not refuse it, and the docblock claimed the rule came from WordPress — exactly the way a
 * false belief gets inherited. That is why divergences are now named out loud.
 */
final class EntityStubsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_insert_override'] = null;
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_usermeta'] = [];
        $GLOBALS['wp_test_user_id_seq'] = 0;
        $GLOBALS['wp_test_insert_user_override'] = null;
        $GLOBALS['wp_test_term_store'] = [];
        $GLOBALS['wp_test_termmeta'] = [];
        $GLOBALS['wp_test_term_id_seq'] = 0;
        $GLOBALS['wp_test_insert_term_override'] = null;
    }

    public function test_wp_insert_post_without_an_id_creates_a_new_post(): void
    {
        $first = wp_insert_post(['post_title' => 'One', 'post_type' => 'post'], true);
        $second = wp_insert_post(['post_title' => 'Two', 'post_type' => 'post'], true);

        self::assertSame(1, $first);
        self::assertSame(2, $second);
        self::assertCount(2, $GLOBALS['wp_test_posts']);
    }

    public function test_wp_insert_post_with_an_existing_id_updates_that_post(): void
    {
        $id = wp_insert_post(['post_title' => 'Original', 'post_type' => 'post'], true);

        $result = wp_insert_post(['ID' => $id, 'post_title' => 'Overwritten'], true);

        self::assertSame($id, $result);
        self::assertSame('Overwritten', $GLOBALS['wp_test_posts'][$id]['post_title']);
        self::assertCount(1, $GLOBALS['wp_test_posts'], 'an ID makes this an update, not an insert');
    }

    public function test_wp_insert_post_with_an_unknown_id_is_refused(): void
    {
        $error = wp_insert_post(['ID' => 99, 'post_title' => 'Nowhere'], true);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('invalid_post', $error->get_error_code());
        self::assertSame([], $GLOBALS['wp_test_posts']);
    }

    public function test_wp_insert_post_with_an_unknown_id_returns_zero_without_wp_error(): void
    {
        self::assertSame(0, wp_insert_post(['ID' => 99, 'post_title' => 'Nowhere']));
    }

    public function test_wp_insert_user_with_an_existing_id_updates_that_user(): void
    {
        $id = wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);
        self::assertSame(1, $id);

        $result = wp_insert_user(['ID' => $id, 'user_email' => 'new@example.com']);

        self::assertSame($id, $result);
        self::assertSame('new@example.com', $GLOBALS['wp_test_users'][$id]['user_email']);
        self::assertSame('alice', $GLOBALS['wp_test_users'][$id]['user_login'], 'the stored login survives');
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_wp_insert_user_with_an_unknown_id_is_refused(): void
    {
        $error = wp_insert_user(['ID' => 99, 'user_login' => 'ghost', 'user_email' => 'g@example.com']);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('invalid_user_id', $error->get_error_code());
        self::assertSame([], $GLOBALS['wp_test_users']);
    }

    public function test_wp_insert_user_refuses_a_duplicate_login(): void
    {
        wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);

        $error = wp_insert_user(['user_login' => 'alice', 'user_email' => 'other@example.com']);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('existing_user_login', $error->get_error_code());
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_wp_insert_user_refuses_a_duplicate_email(): void
    {
        wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);

        $error = wp_insert_user(['user_login' => 'bob', 'user_email' => 'a@example.com']);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('existing_user_email', $error->get_error_code());
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }

    public function test_wp_insert_user_lets_an_update_keep_its_own_login_and_email(): void
    {
        // Neither check fires: the login check is create-only, and the email check is skipped
        // when the address is not changing. A user is not a duplicate of itself.
        $id = wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);

        $result = wp_insert_user(['ID' => $id, 'user_login' => 'alice', 'user_email' => 'a@example.com']);

        self::assertSame($id, $result);
    }

    public function test_wp_insert_user_login_uniqueness_is_create_only(): void
    {
        // `if ( ! $update && username_exists( $user_login ) )` (user.php:2270) -- the guard is
        // unconditional, so an update may take a login another account already holds. This is
        // the half that really is `! $update`.
        wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);
        $bob = wp_insert_user(['user_login' => 'bob', 'user_email' => 'b@example.com']);

        $result = wp_insert_user(['ID' => $bob, 'user_login' => 'alice']);

        self::assertSame($bob, $result);
    }

    public function test_wp_insert_user_email_uniqueness_also_applies_to_a_changing_update(): void
    {
        // The email check is NOT simply `! $update` -- user.php:2344-2349 also fires it on an
        // update whose address is changing to one that already exists. An earlier version of
        // this stub returned before any check on the update path, and its comment claimed
        // both guards were alike.
        wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);
        $bob = wp_insert_user(['user_login' => 'bob', 'user_email' => 'b@example.com']);

        $error = wp_insert_user(['ID' => $bob, 'user_email' => 'a@example.com']);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('existing_user_email', $error->get_error_code());
        self::assertSame('b@example.com', $GLOBALS['wp_test_users'][$bob]['user_email'], 'the update did not land');
    }

    public function test_wp_insert_user_email_comparison_ignores_case(): void
    {
        // `0 !== strcasecmp( … )` for the change test, and email_exists() goes through SQL.
        wp_insert_user(['user_login' => 'alice', 'user_email' => 'a@example.com']);

        $error = wp_insert_user(['user_login' => 'bob', 'user_email' => 'A@Example.com']);

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('existing_user_email', $error->get_error_code());
    }

    public function test_wp_insert_term_refuses_a_duplicate_name_in_the_same_taxonomy(): void
    {
        $first = wp_insert_term('Fiction', 'category');
        self::assertIsArray($first);

        $error = wp_insert_term('Fiction', 'category');

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('term_exists', $error->get_error_code());
        // The existing term id travels as the error's data, which is what callers use to
        // recover the term they collided with. Mimicking the code without the data would be
        // mimicking half the function.
        self::assertSame($first['term_id'], $error->get_error_data());
        self::assertCount(1, $GLOBALS['wp_test_term_store']);
    }

    public function test_wp_insert_term_matches_a_duplicate_name_case_insensitively(): void
    {
        // taxonomy.php compares `strtolower( $name ) === strtolower( $_match->name )`.
        wp_insert_term('Fiction', 'category');

        $error = wp_insert_term('fiction', 'category');

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('term_exists', $error->get_error_code());
    }

    public function test_wp_insert_terms_message_names_the_parent_for_a_hierarchical_taxonomy(): void
    {
        // taxonomy.php:2567 vs the else arm below it. Not cosmetic: TermDestination::upsert()
        // passes get_error_message() into ImportResult::failed(), so this exact text is what
        // a user reads in their run log. `category` is hierarchical and `post_tag` is not --
        // create_initial_taxonomies() registers them that way.
        wp_insert_term('Fiction', 'category');
        wp_insert_term('Fiction', 'post_tag');

        $hierarchical = wp_insert_term('Fiction', 'category');
        $flat = wp_insert_term('Fiction', 'post_tag');

        self::assertInstanceOf(WP_Error::class, $hierarchical);
        self::assertInstanceOf(WP_Error::class, $flat);
        self::assertSame(
            'A term with the name provided already exists with this parent.',
            $hierarchical->get_error_message(),
        );
        self::assertSame(
            'A term with the name provided already exists in this taxonomy.',
            $flat->get_error_message(),
        );
    }

    public function test_wp_insert_term_does_not_refuse_a_slug_collision_on_its_own(): void
    {
        // WordPress refuses on a NAME match and nothing else -- both term_exists returns are
        // nested inside `if ( $name_match )`. A slug colliding with a differently named term
        // never reaches them: it falls through to wp_unique_term_slug(), which suffixes the
        // slug and inserts. The stub used to refuse this, under a docblock claiming to
        // describe WordPress.
        wp_insert_term('Fiction', 'category', ['slug' => 'fiction']);

        $second = wp_insert_term('Something Else', 'category', ['slug' => 'fiction']);

        self::assertIsArray($second);
        self::assertCount(2, $GLOBALS['wp_test_term_store']);
        self::assertSame('fiction-2', $GLOBALS['wp_test_term_store'][$second['term_id']]['slug']);
    }

    public function test_wp_insert_term_allows_a_duplicate_name_when_a_unique_slug_is_supplied(): void
    {
        // The comment above core's check says so outright: duplicate names are prevented
        // "unless a unique slug has been explicitly provided".
        wp_insert_term('Fiction', 'category', ['slug' => 'fiction']);

        $second = wp_insert_term('Fiction', 'category', ['slug' => 'fiction-books']);

        self::assertIsArray($second);
        self::assertSame('fiction-books', $GLOBALS['wp_test_term_store'][$second['term_id']]['slug']);
    }

    public function test_wp_insert_term_allows_the_same_name_under_a_different_parent(): void
    {
        // The name match is scoped to `'parent' => $args['parent']`, which is what makes
        // this a duplicate "at the same level of a taxonomy hierarchy" rather than anywhere.
        wp_insert_term('Fiction', 'category', ['parent' => 0]);

        $second = wp_insert_term('Fiction', 'category', ['parent' => 9]);

        self::assertIsArray($second);
        self::assertCount(2, $GLOBALS['wp_test_term_store']);
    }

    public function test_wp_insert_term_derives_a_slug_from_the_name_when_none_is_usable(): void
    {
        // `$slug_provided = ! empty( $args['slug'] )`, so an explicitly empty slug is not a
        // slug: it is derived from the name like an absent one. `??` alone kept the '' and
        // diverged.
        $result = wp_insert_term('Fiction Books', 'category', ['slug' => '']);

        self::assertIsArray($result);
        self::assertSame('fiction-books', $GLOBALS['wp_test_term_store'][$result['term_id']]['slug']);
    }

    public function test_wp_insert_term_allows_the_same_name_in_a_different_taxonomy(): void
    {
        wp_insert_term('Fiction', 'category');

        $second = wp_insert_term('Fiction', 'genre');

        self::assertIsArray($second);
        self::assertCount(2, $GLOBALS['wp_test_term_store']);
    }
}
