<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Cli\ImportCommand;
use FluxImporter\Plugin;
use FluxImporter\Tests\WordPress\TestCase;
use WP_User;

/**
 * A user import writes users only as WordPress lets the user running it (WordPress.org review, round 1): creating one
 * takes `create_users`, updating one `edit_user` for that user, giving a role `promote_users`. Each record is checked,
 * in a dry run and as it is written, whoever runs the import: an admin over REST, a schedule as the user who armed it,
 * WP-CLI as its `--user`. A refused record fails with `user_not_allowed`. A password is set only on a new user.
 */
final class UserCapabilitiesTest extends TestCase
{
    use JobFixtures;

    private const IMPORTER = 'flux_importer_only';

    protected function setUp(): void
    {
        parent::setUp();
        // Runs imports (manage_options) and nothing else about users.
        add_role(self::IMPORTER, 'Importer only', ['read' => true, 'manage_options' => true]);
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        remove_role(self::IMPORTER);
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_creating_users_needs_create_users(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $file = $this->upload("sku,name\ncap-1,One\n");
        wp_set_current_user($this->importer());
        self::assertFalse(current_user_can('create_users'));

        $dry = $this->dryRun($template, $file);

        self::assertSame(1, $dry['counters']['failed'], (string) wp_json_encode($dry));
        $error = self::rows((int) $dry['id'])[0]->errors[0] ?? [];
        self::assertSame(['user', 'user_not_allowed'], [$error['field'] ?? null, $error['code'] ?? null]);
        self::assertSame(
            'The user running the import can\'t create users (create_users), so the record is not imported',
            $error['message'] ?? null,
        );
        self::assertFalse(get_user_by('login', 'cap-1'));
    }

    public function test_updating_a_user_needs_edit_user_for_them(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $this->import($template, $this->upload("sku,name\ncap-2,Two\n"));
        $user = get_user_by('login', 'cap-2');
        self::assertInstanceOf(WP_User::class, $user);
        $importer = get_user_by('id', $this->importer());
        self::assertInstanceOf(WP_User::class, $importer);
        $importer->add_cap('create_users');
        wp_set_current_user($importer->ID);
        self::assertFalse(current_user_can('edit_user', $user->ID));

        $job = $this->dryRun($template, $this->upload("sku,name\ncap-2,Changed\n"));

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        $error = self::rows((int) $job['id'])[0]->errors[0] ?? [];
        self::assertSame('user_not_allowed', $error['code'] ?? null);
        self::assertSame(
            'The user running the import can\'t edit this user (edit_user), so the record is not imported',
            $error['message'] ?? null,
        );
        self::assertSame('Two', get_user_by('id', $user->ID)->display_name);
    }

    public function test_giving_a_role_needs_promote_users(): void
    {
        $template = self::template();
        $template['fields']['role'] = ['type' => 'text', 'from' => 'role'];
        $id = $this->saveTemplate('Members with roles', $template);
        $importer = get_user_by('id', $this->importer());
        self::assertInstanceOf(WP_User::class, $importer);
        $importer->add_cap('create_users');
        wp_set_current_user($importer->ID);
        if (is_multisite()) {
            // On a network, only where the network lets site admins add users.
            update_site_option('add_new_users', 1);
        }

        $job = $this->dryRun($id, $this->upload("sku,name,role\ncap-3,Three,author\ncap-4,Four,\n"));

        self::assertSame([1, 1], [$job['counters']['failed'], $job['counters']['created']], (string) wp_json_encode($job));
        $error = self::rows((int) $job['id'])[0]->errors[0] ?? [];
        self::assertSame('user_not_allowed', $error['code'] ?? null);
        self::assertStringContainsString('(promote_users)', $error['message'] ?? '');
    }

    public function test_the_write_checks_too_when_the_user_changes_after_the_dry_run(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $dry = $this->dryRun($template, $this->upload("sku,name\ncap-5,Five\n"));
        self::assertSame(1, $dry['counters']['created'], (string) wp_json_encode($dry));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status());
        wp_set_current_user($this->importer());

        $job = $this->drive((int) $started->get_data()['id']);

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame('user_not_allowed', self::rows((int) $job['id'])[0]->errors[0]['code'] ?? null);
        self::assertFalse(get_user_by('login', 'cap-5'));
    }

    public function test_wp_cli_without_a_user_creates_none(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $file = $this->tempFile("sku,name\ncap-6,Six\n");
        wp_set_current_user(0);

        $job = Plugin::getInstance()->container()->get(ImportCommand::class)->run(['template' => $template, 'file' => $file]);

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertFalse(get_user_by('login', 'cap-6'));

        wp_set_current_user(1);
        $job = Plugin::getInstance()->container()->get(ImportCommand::class)->run(['template' => $template, 'file' => $file]);

        self::assertSame(1, $job['counters']['created'], 'with --user=<an admin> it does');
    }

    public function test_a_password_is_set_on_a_new_user_and_never_on_an_update(): void
    {
        $template = self::template();
        $template['fields']['user_pass'] = ['type' => 'text', 'from' => 'pass'];
        $template['rules'] = ['updateFields' => ['display_name', 'user_pass']];
        $id = $this->saveTemplate('Members with passwords', $template);

        $this->import($id, $this->upload("sku,name,pass\ncap-7,Seven,first-Secret-1\ncap-8,Eight,\n"));

        $seven = get_user_by('login', 'cap-7');
        $eight = get_user_by('login', 'cap-8');
        self::assertInstanceOf(WP_User::class, $seven);
        self::assertInstanceOf(WP_User::class, $eight);
        self::assertTrue(wp_check_password('first-Secret-1', $seven->user_pass, $seven->ID), 'a new user gets it');
        self::assertNotSame('', $eight->user_pass, 'without one, WordPress generates one');

        $job = $this->import($id, $this->upload("sku,name,pass\ncap-7,Seven again,second-Secret-2\n"));

        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        $seven = get_user_by('id', $seven->ID);
        self::assertInstanceOf(WP_User::class, $seven);
        self::assertSame('Seven again', $seven->display_name);
        self::assertTrue(wp_check_password('first-Secret-1', $seven->user_pass, $seven->ID), 'an update keeps it');
    }

    public function test_a_rollback_leaves_users_it_may_not_delete(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $job = $this->import($template, $this->upload("sku,name\ncap-9,Nine\n"));
        $user = get_user_by('login', 'cap-9');
        self::assertInstanceOf(WP_User::class, $user);
        wp_set_current_user($this->importer());

        $rollback = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
        $done = $this->drive((int) $rollback->get_data()['id']);

        self::assertSame(1, $done['counters']['failed'], (string) wp_json_encode($done));
        $error = self::rows((int) $done['id'])[0]->errors[0] ?? [];
        self::assertSame('user_not_allowed', $error['code'] ?? null);
        // On a network, a rollback takes the user off the site rather than deleting the account.
        self::assertStringContainsString(is_multisite() ? '(remove_user)' : '(delete_user)', $error['message'] ?? '');
        self::assertInstanceOf(WP_User::class, get_user_by('id', $user->ID), 'the user stays');
    }

    /**
     * WordPress.org review, round 2 (Ruling B): an import never changes a user who can manage the site or its users,
     * such as a member promoted to administrator since the import made them, or one given such a capability directly,
     * on a stock site and on every path.
     */
    public function test_an_import_leaves_a_user_who_can_manage_the_site(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $this->import($template, $this->upload("sku,name\ncap-10,Ten\ncap-11,Eleven\n"));
        $promoted = get_user_by('login', 'cap-10');
        $granted = get_user_by('login', 'cap-11');
        self::assertInstanceOf(WP_User::class, $promoted);
        self::assertInstanceOf(WP_User::class, $granted);
        $promoted->set_role('administrator');
        $granted->add_cap('manage_options');

        $csv = "sku,name\ncap-10,Changed\ncap-11,Changed\n";
        $dry = $this->dryRun($template, $this->upload($csv));
        $real = $this->import($template, $this->upload($csv));

        $message = 'The user running the import can\'t change a user who can manage the site or its users '
            . '(manage_options), so the record is not imported';
        foreach ([$dry, $real] as $job) {
            self::assertSame(2, $job['counters']['failed'], (string) wp_json_encode($job));
            foreach (self::rows((int) $job['id']) as $row) {
                self::assertSame(['user_not_allowed', $message], [$row->errors[0]['code'] ?? null, $row->errors[0]['message'] ?? null]);
            }
        }
        self::assertSame('Ten', get_user_by('id', $promoted->ID)->display_name);
        self::assertSame('Eleven', get_user_by('id', $granted->ID)->display_name);
    }

    /**
     * Review of round 2, I1: a blank role cell on an existing user leaves their roles as they are. The runner's own
     * account, an administrator, is never changed at all.
     */
    public function test_a_blank_role_never_takes_a_users_roles(): void
    {
        $template = self::template();
        $template['fields']['role'] = ['type' => 'text', 'from' => 'role'];
        $id = $this->saveTemplate('Members with roles', $template);
        $this->import($id, $this->upload("sku,name,role\ncap-20,Twenty,author\ncap-21,TwentyOne,editor\n"));
        $runner = get_user_by('login', 'cap-21');
        self::assertInstanceOf(WP_User::class, $runner);
        $runner->set_role('administrator');

        $job = $this->import($id, $this->upload("sku,name,role\ncap-20,Changed,\n"));
        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertSame(['author'], array_values(get_user_by('login', 'cap-20')->roles));
        self::assertSame('Changed', get_user_by('login', 'cap-20')->display_name);

        wp_set_current_user($runner->ID);
        $own = $this->import($id, $this->upload("sku,name,role\ncap-21,Changed,\n"));
        self::assertSame(1, $own['counters']['failed'], (string) wp_json_encode($own));
        clean_user_cache($runner->ID);
        self::assertSame(['administrator'], array_values(get_user_by('id', $runner->ID)->roles));
    }

    /**
     * WordPress.org review, round 2: a rollback puts a user's earlier role back only as the user running it may give
     * it (`promote_user`, and the role among `get_editable_roles()`). A user it may not change fails with the reason;
     * the rest of the rollback goes on.
     */
    public function test_a_rollback_puts_a_role_back_only_with_promote_users(): void
    {
        $template = self::template();
        $template['fields']['role'] = ['type' => 'text', 'from' => 'role'];
        $id = $this->saveTemplate('Members with roles', $template);
        $this->import($id, $this->upload("sku,name,role\ncap-11,Eleven,author\ncap-12,Twelve,author\n"));
        $update = $this->import($id, $this->upload("sku,name,role\ncap-11,Eleven,editor\ncap-12,Changed,author\n"));
        self::assertSame(2, $update['counters']['updated'], (string) wp_json_encode($update));
        $editorOfUsers = $this->importer();
        $runner = get_user_by('id', $editorOfUsers);
        self::assertInstanceOf(WP_User::class, $runner);
        foreach (['list_users', 'edit_users'] as $cap) {
            $runner->add_cap($cap);
        }
        if (is_multisite()) {
            $runner->add_cap('manage_network_users');
        }
        wp_set_current_user($editorOfUsers);
        self::assertFalse(current_user_can('promote_users'));

        $rollback = $this->call('POST', '/jobs/' . $update['id'] . '/rollback');
        self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
        $done = $this->drive((int) $rollback->get_data()['id']);

        self::assertSame([1, 1], [$done['counters']['failed'], $done['counters']['reverted'] ?? null], (string) wp_json_encode($done));
        $failed = array_values(array_filter(self::rows((int) $done['id']), static fn ($r): bool => 'failed' === $r->status));
        self::assertSame('cap-11', $failed[0]->sourceKey);
        self::assertSame(
            'The user running the rollback can\'t give this user a role (promote_user), so the user is left as they are',
            $failed[0]->errors[0]['message'] ?? null,
        );
        self::assertSame(['editor'], array_values(get_user_by('login', 'cap-11')->roles), 'left as it is');
        self::assertSame('Twelve', get_user_by('login', 'cap-12')->display_name, 'the rest was rolled back');
    }

    public function test_a_rollback_never_gives_back_a_role_the_runner_cant_give(): void
    {
        $template = self::template();
        $template['fields']['role'] = ['type' => 'text', 'from' => 'role'];
        $id = $this->saveTemplate('Members with roles', $template);
        $this->import($id, $this->upload("sku,name,role\ncap-13,Thirteen,editor\n"));
        $user = get_user_by('login', 'cap-13');
        self::assertInstanceOf(WP_User::class, $user);
        $update = $this->import($id, $this->upload("sku,name,role\ncap-13,Thirteen,author\n"));
        self::assertSame(1, $update['counters']['updated'], (string) wp_json_encode($update));

        // A site whose `editable_roles` no longer lets the runner give editor.
        add_filter('editable_roles', [self::class, 'withoutEditor']);
        try {
            $rollback = $this->call('POST', '/jobs/' . $update['id'] . '/rollback');
            self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
            $done = $this->drive((int) $rollback->get_data()['id']);
        } finally {
            remove_filter('editable_roles', [self::class, 'withoutEditor']);
        }

        self::assertSame(1, $done['counters']['failed'], (string) wp_json_encode($done));
        self::assertSame(
            'The user running the rollback can\'t give this user back the role "editor" (it is not among the '
            . 'roles they may give), so the user is left as they are',
            self::rows((int) $done['id'])[0]->errors[0]['message'] ?? null,
        );
        self::assertSame(['author'], array_values(get_user_by('id', $user->ID)->roles));
    }

    public function test_a_rollback_leaves_users_promoted_since_the_import(): void
    {
        $template = $this->saveTemplate('Members', self::template());
        $this->import($template, $this->upload("sku,name\ncap-15,Fifteen\n"));
        $job = $this->import($template, $this->upload("sku,name\ncap-14,Fourteen\ncap-15,Changed\n"));
        self::assertSame([1, 1], [$job['counters']['created'], $job['counters']['updated']], (string) wp_json_encode($job));
        foreach (['cap-14', 'cap-15'] as $login) {
            get_user_by('login', $login)->set_role('administrator');
        }

        // A stock site: no `editable_roles` filter.
        $rollback = $this->call('POST', '/jobs/' . $job['id'] . '/rollback');
        self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
        $done = $this->drive((int) $rollback->get_data()['id']);

        self::assertSame(2, $done['counters']['failed'], (string) wp_json_encode($done));
        foreach (self::rows((int) $done['id']) as $row) {
            self::assertSame(
                'The user running the rollback can\'t change a user who can manage the site or its users '
                . '(manage_options), so the user is left as they are',
                $row->errors[0]['message'] ?? null,
            );
        }
        self::assertInstanceOf(WP_User::class, get_user_by('login', 'cap-14'), 'not deleted');
        self::assertSame('Changed', get_user_by('login', 'cap-15')->display_name, 'not put back');
    }

    /**
     * @param  array<string, mixed> $roles
     * @return array<string, mixed>
     */
    public static function withoutEditor(array $roles): array
    {
        unset($roles['editor']);

        return $roles;
    }

    private function importer(): int
    {
        $id = wp_insert_user([
            'user_login' => 'flux-importer-only-' . wp_generate_password(6, false),
            'user_pass' => wp_generate_password(),
            'role' => self::IMPORTER,
        ]);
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
            'target' => ['entity' => 'user'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'expr' => 'sku & "@example.test"'],
                'display_name' => ['type' => 'text', 'from' => 'name'],
            ],
        ];
    }
}
