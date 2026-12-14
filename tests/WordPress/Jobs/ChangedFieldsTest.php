<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Tests\WordPress\TestCase;
use WP_User;

/**
 * A mapped `user_pass` is write-only, and an update sends WordPress only the fields that changed (spec J8, J9;
 * Ruling 28).
 */
final class ChangedFieldsTest extends TestCase
{
    use JobFixtures;

    private const PASSWORD = 'Correct-Horse-7731';

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(1);
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_a_mapped_password_is_never_kept_shown_or_passed_on(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Passwords', self::usersTemplate());
        $csv = "sku,email,pass,price\npw-1,pw-1@example.test," . self::PASSWORD . ",3\n";

        $dry = $this->dryRun($templateId, $this->upload($csv));
        $changes = array_column(self::rows((int) $dry['id'])[0]->changes, 'after', 'field');
        self::assertSame('[set]', $changes['user_pass'], 'the plan shows that a password is set, not which');

        $contexts = [];
        $listen = static function (int $id, array $context) use (&$contexts): void {
            $contexts[] = $context;
        };
        add_action(Hooks::RECORD_WRITTEN, $listen, 10, 2);
        try {
            $job = $this->import($templateId, $this->upload($csv));
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $listen, 10);
        }

        self::assertSame(1, $job['counters']['created']);
        $passed = array_column($contexts[0]['changes'], 'after', 'field');
        self::assertSame('[set]', $passed['user_pass'], 'listeners get the marker');
        $stored = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_records WHERE changes LIKE %s",
            '%' . $wpdb->esc_like(self::PASSWORD) . '%',
        ));
        self::assertSame(0, $stored, 'no record row holds the password');
        $user = get_user_by('login', 'pw-1');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertTrue(wp_check_password(self::PASSWORD, $user->user_pass, $user->ID), 'a new user gets it');
        $fingerprints = get_user_meta($user->ID, Fingerprints::META_KEY, true);
        self::assertIsArray($fingerprints);
        self::assertArrayNotHasKey('user_pass', $fingerprints, 'no hash of it is kept');
    }

    /**
     * An import sets a password only on the user it creates (WordPress.org review): an existing user's password is
     * theirs, so an update never changes it, even when `updateFields` names it.
     */
    public function test_an_update_never_sets_the_password(): void
    {
        $template = self::usersTemplate();
        $templateId = $this->saveTemplate('Password updates', $template);
        $this->import($templateId, $this->upload("sku,email,pass,price\npw-2,pw-2@example.test,first-Pass-1,3\n"));

        $this->import($templateId, $this->upload("sku,email,pass,price\npw-2,pw-2@example.test,second-Pass-2,4\n"));
        $user = get_user_by('login', 'pw-2');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertTrue(wp_check_password('first-Pass-1', $user->user_pass, $user->ID), 'unlisted: kept');
        self::assertSame('4', get_user_meta($user->ID, 'price', true));

        $template['rules'] = ['updateFields' => ['user_pass', 'meta:price']];
        $listed = $this->saveTemplate('Password updates listed', $template);
        $this->import($listed, $this->upload("sku,email,pass,price\npw-2,pw-2@example.test,second-Pass-2,4\n"));
        $user = get_user_by('login', 'pw-2');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertTrue(wp_check_password('first-Pass-1', $user->user_pass, $user->ID), 'listed: kept too');
    }

    public function test_an_unchanged_password_sends_no_password_change_email(): void
    {
        $template = self::usersTemplate();
        $template['rules'] = ['updateFields' => ['user_pass', 'user_email', 'meta:price']];
        $templateId = $this->saveTemplate('Password mail', $template);
        $this->import($templateId, $this->upload("sku,email,pass,price\npw-3,pw-3@example.test,same-Pass-3,3\n"));

        $mails = 0;
        $count = static function (bool $send) use (&$mails): bool {
            ++$mails;
            return false;
        };
        add_filter('send_password_change_email', $count);
        try {
            $job = $this->import($templateId, $this->upload("sku,email,pass,price\npw-3,pw-3@example.test,same-Pass-3,9\n"));
        } finally {
            remove_filter('send_password_change_email', $count);
        }

        self::assertSame(1, $job['counters']['updated']);
        self::assertSame(0, $mails, 'the password did not change, so WordPress was not given it');
        $user = get_user_by('login', 'pw-3');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertSame('9', get_user_meta($user->ID, 'price', true));
    }

    public function test_an_unchanged_post_content_is_not_filtered_again(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_content'] = ['type' => 'text', 'from' => 'body'];
        $templateId = $this->saveTemplate('Kept content', $template);
        $body = "<p>Hi</p><iframe src='https://example.com/embed'></iframe>";
        $csv = static fn (string $name): string => "sku,name,price,body\nKC1,{$name},3,\"{$body}\"\n";
        $this->import($templateId, $this->upload($csv('Lamp')));
        self::assertSame('<p>Hi</p>', self::postFor('KC1')->post_content, 'kses takes the iframe out for anyone');

        // An administrator adds an embed by hand, in WordPress.
        wp_update_post(['ID' => self::postFor('KC1')->ID, 'post_content' => $body]);
        self::assertStringContainsString('<iframe', self::postFor('KC1')->post_content);

        // An author has no unfiltered_html: what they save goes through kses.
        $author = wp_insert_user(['user_login' => 'kses-author-' . wp_rand(), 'user_pass' => 'x', 'role' => 'author']);
        self::assertIsInt($author);
        wp_set_current_user($author);
        $path = $this->tempFile($csv('Lamp renamed'));
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
        $job = self::runner()->runToEnd($id);

        self::assertSame(1, $job['counters']['updated']);
        $post = self::postFor('KC1');
        self::assertSame('Lamp renamed', $post->post_title);
        self::assertStringContainsString('<iframe', $post->post_content, 'the content it did not change stays');
    }

    public function test_a_mapped_status_is_kept_when_only_the_title_changes(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_status'] = ['type' => 'text', 'from' => 'status'];
        $templateId = $this->saveTemplate('Kept status', $template);
        $csv = static fn (string $name): string => "sku,name,price,status\nKS1,{$name},3,private\n";
        $this->import($templateId, $this->upload($csv('Lamp')), ['publish' => true]);
        self::assertSame('private', self::postFor('KS1')->post_status);

        $job = $this->import($templateId, $this->upload($csv('Lamp renamed')), ['publish' => true]);

        self::assertSame(1, $job['counters']['updated']);
        $post = self::postFor('KS1');
        self::assertSame('Lamp renamed', $post->post_title);
        self::assertSame('private', $post->post_status, 'an unchanged mapped status is not replaced by publish');
    }

    public function test_the_kept_text_is_only_the_imported_posts(): void
    {
        $template = self::postsTemplate();
        $template['fields']['post_content'] = ['type' => 'text', 'from' => 'body'];
        $templateId = $this->saveTemplate('Kept text scope', $template);
        $csv = static fn (string $name): string => "sku,name,price,body\nKT1,{$name},3,Imported body\n";
        $this->import($templateId, $this->upload($csv('Lamp')));
        $imported = self::postFor('KT1')->ID;

        // A listener saves another post while the imported one is being updated.
        $side = null;
        $listen = static function (int $postId) use (&$side, $imported): void {
            if ($postId !== $imported || null !== $side) {
                return;
            }
            $side = 0;
            $side = wp_insert_post([
                'post_title' => 'Side note',
                'post_content' => 'Side body',
                'post_excerpt' => 'Side excerpt',
                'post_status' => 'draft',
            ]);
        };
        add_action('save_post', $listen);
        try {
            $this->import($templateId, $this->upload($csv('Lamp renamed')));
        } finally {
            remove_action('save_post', $listen);
        }

        self::assertIsInt($side);
        self::assertGreaterThan(0, $side);
        $other = get_post($side);
        self::assertSame('Side note', $other->post_title);
        self::assertSame('Side body', $other->post_content, 'the other post keeps its own content');
        self::assertSame('Side excerpt', $other->post_excerpt);
        self::assertSame('Imported body', self::postFor('KT1')->post_content);
        wp_delete_post($side, true);
    }

    public function test_a_password_typed_other_than_text_is_write_only_too(): void
    {
        global $wpdb;
        $template = self::usersTemplate();
        $template['fields']['user_pass'] = ['type' => 'number', 'from' => 'pass'];
        $template['rules'] = ['updateFields' => ['user_pass', 'meta:price']];
        $templateId = $this->saveTemplate('Number passwords', $template);
        $csv = "sku,email,pass,price\nnp-1,np-1@example.test,Secret-Word-55,3\nnp-2,np-2@example.test,90817263,3\n";

        $dry = $this->dryRun($templateId, $this->upload($csv));
        $rows = self::rows((int) $dry['id']);
        self::assertSame('failed', $rows[0]->status);
        self::assertSame('user_pass', $rows[0]->errors[0]['field'] ?? null);
        self::assertStringNotContainsString('Secret-Word', (string) wp_json_encode($rows[0]->errors), 'the error does not repeat it');
        $changes = array_column($rows[1]->changes, 'after', 'field');
        self::assertSame('[set]', $changes['user_pass'] ?? null, 'a number password shows as set');

        $this->import($templateId, $this->upload($csv));
        $this->import($templateId, $this->upload(str_replace('90817263', '11223344', $csv)));

        $user = get_user_by('login', 'np-2');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertTrue(wp_check_password('90817263', $user->user_pass, $user->ID), 'named in updateFields: kept');
        $leaked = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_records WHERE changes LIKE %s OR errors LIKE %s"
            . ' OR changes LIKE %s OR changes LIKE %s',
            '%Secret-Word%',
            '%Secret-Word%',
            '%90817263%',
            '%11223344%',
        ));
        self::assertSame(0, $leaked, 'no record row holds a password');
    }

    /**
     * @return array<string, mixed>
     */
    private static function usersTemplate(): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'from' => 'email'],
                'user_pass'  => ['type' => 'text', 'from' => 'pass'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
        ];
    }
}
