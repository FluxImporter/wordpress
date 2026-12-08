<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\RecordRow;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `post_author` (parity slice 11, spec D7): an existing user, by ID, then login, then email; never created.
 */
final class AuthorsTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_author_by_id_login_email_never_created(): void
    {
        global $wpdb;
        $ann = self::user('flux-ann', 'ann@example.test');
        $bob = self::user('flux-bob', 'bob@example.test');
        $cat = self::user('flux-cat', 'cat@example.test');
        // A login made of digits is still a login: an ID that matches no user falls through to it.
        $digits = self::user('987654321', 'digits@example.test');
        $users = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
        $csv = "sku,name,author\n"
            . "A1,By ID,{$ann}\n"
            . "A2,By login,flux-bob\n"
            . "A3,By email,cat@example.test\n"
            . "A4,Digits login,987654321\n"
            . "A5,Nobody,ghost@example.test\n"
            . "A6,Padded ID,0{$ann}\n";

        $job = $this->import($this->saveTemplate('Authors', self::template()), $this->upload($csv));

        self::assertSame([4, 2], [$job['counters']['created'], $job['counters']['failed']]);
        self::assertSame(
            [$ann, $bob, $cat, $digits],
            array_map(static fn (string $key): int => (int) self::postFor($key)->post_author, ['A1', 'A2', 'A3', 'A4']),
        );
        $rows = self::rows((int) $job['id']);
        self::assertSame(['post_author', 'author_not_found'], [$rows[4]->errors[0]['field'] ?? null, $rows[4]->errors[0]['code'] ?? null]);
        self::assertSame('No user of this site has the ID, login or email "ghost@example.test"', $rows[4]->errors[0]['message']);
        self::assertSame('author_not_found', $rows[5]->errors[0]['code'] ?? null, 'only an ID\'s own digits are an ID');
        self::assertSame($users, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"), 'no user is created');
        self::assertFalse(get_user_by('email', 'ghost@example.test'));
    }

    public function test_an_unchanged_feed_stays_unchanged_and_a_new_author_updates(): void
    {
        $ann = self::user('flux-ann', 'ann@example.test');
        $bob = self::user('flux-bob', 'bob@example.test');
        $templateId = $this->saveTemplate('Authors', self::template());
        $this->import($templateId, $this->upload("sku,name,author\nB1,Book,flux-ann\n"));

        $again = $this->import($templateId, $this->upload("sku,name,author\nB1,Book,flux-ann\n"));
        $moved = $this->import($templateId, $this->upload("sku,name,author\nB1,Book,bob@example.test\n"));

        self::assertSame(1, $again['counters']['unchanged']);
        self::assertSame(1, $moved['counters']['updated']);
        $change = self::rows((int) $moved['id'])[0]->changes;
        self::assertSame([['field' => 'post_author', 'before' => $ann, 'after' => $bob]], $change);
        self::assertSame($bob, (int) self::postFor('B1')->post_author);
    }

    public function test_a_dry_run_reports_the_missing_author(): void
    {
        $dry = $this->dryRun($this->saveTemplate('Authors', self::template()), $this->upload("sku,name,author\nD1,Book,nobody\n"));

        $row = self::rows((int) $dry['id'])[0];
        self::assertSame([RecordRow::FAILED, 'author_not_found'], [$row->status, $row->errors[0]['code'] ?? null]);
    }

    private static function user(string $login, string $email): int
    {
        $id = wp_insert_user(['user_login' => $login, 'user_email' => $email, 'user_pass' => wp_generate_password()]);
        self::assertIsInt($id);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_author' => ['type' => 'text', 'from' => 'author'],
            ],
        ];
    }
}
