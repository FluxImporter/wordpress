<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

/**
 * Both tests write the same option and post and switch the current user, after asserting that none of it is there.
 * The suite runs in random order, so whichever test runs second fails unless each test starts from a clean state.
 */
final class IsolationTest extends TestCase
{
    private const OPTION = 'flux_importer_isolation_probe';
    private const TITLE = 'Flux Importer isolation probe';

    public function test_writes_are_rolled_back_before_the_next_test(): void
    {
        $this->assertCleanStateThenWrite();
    }

    public function test_starts_clean_whichever_test_ran_first(): void
    {
        $this->assertCleanStateThenWrite();
    }

    private function assertCleanStateThenWrite(): void
    {
        self::assertFalse(get_option(self::OPTION), 'An option written by another test is still there.');
        self::assertSame([], $this->probePosts(), 'A post written by another test is still there.');
        self::assertSame(0, get_current_user_id(), 'A user set by another test is still current.');

        self::assertTrue(update_option(self::OPTION, 'written'));
        self::assertIsInt(wp_insert_post(['post_title' => self::TITLE, 'post_status' => 'publish'], true));
        wp_set_current_user(1);

        self::assertSame('written', get_option(self::OPTION));
        self::assertCount(1, $this->probePosts());
        self::assertSame(1, get_current_user_id());
    }

    /**
     * @return list<int>
     */
    private function probePosts(): array
    {
        global $wpdb;

        $ids = $wpdb->get_col(
            $wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", self::TITLE)
        );

        return array_map('intval', $ids);
    }
}
