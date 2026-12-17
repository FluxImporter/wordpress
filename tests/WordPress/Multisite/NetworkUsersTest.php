<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Multisite;

use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Plugin;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Users on a network (WordPress Task 32 fix round 1). A user account belongs to the whole network, and a site's import
 * only makes it a member of that site:
 *
 * - Ruling 49: a site's rollback removes a user it created from that site only, never the network account, and says so;
 * - Ruling 50: importing that record again adds the user back to the site with the mapped role and updates it,
 *   rather than failing on the taken login or making a second account;
 * - Ruling 51: only with the site's own proof (its import created the user, its rollback took them away). Another
 *   site's user is never touched, even one a template with the same owner string wrote.
 *
 * Each test runs on a new site of its own, switched in. Making a site commits, so there is no transaction.
 */
final class NetworkUsersTest extends TestCase
{
    use JobFixtures;

    private int $site = 0;

    private int $other = 0;

    private string $run = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_multisite()) {
            self::markTestSkipped('Needs a multisite install: run `npm run test:wp:multisite`.');
        }
        $this->run = 'nu' . bin2hex(random_bytes(3));
        $this->site = $this->newSite($this->run);
        switch_to_blog($this->site);
        (new Migrator(FLUX_IMPORTER_DB_VERSION))->run();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        remove_all_actions(Hooks::RECORD_REMOVED);
        while (ms_is_switched()) {
            restore_current_blog();
        }
        wp_set_current_user(0);
        foreach ([$this->site, $this->other] as $site) {
            if ($site > 0) {
                wp_delete_site($site);
            }
        }
        require_once ABSPATH . 'wp-admin/includes/ms.php';
        foreach (get_users(['blog_id' => 0, 'search' => $this->run . 'x*', 'fields' => 'ID']) as $user) {
            wpmu_delete_user((int) $user);
        }
        parent::tearDown();
    }

    public function test_rollback_removes_a_created_user_from_this_site_only(): void
    {
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));
        $job = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,editor\n"));
        self::assertSame(1, $job['counters']['created']);
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);
        self::assertTrue(is_user_member_of_blog($user->ID, $this->site));
        $actions = [];
        add_action(Hooks::RECORD_REMOVED, static function (int $id, array $context) use (&$actions): void {
            $actions[$id] = $context['action'];
        }, 10, 2);

        $done = self::runner()->runToEnd(self::rollback()->start((int) $job['id']));

        self::assertSame('completed', $done['status'], (string) wp_json_encode($done));
        clean_user_cache($user->ID);
        self::assertNotFalse(get_userdata($user->ID), 'the network account stays');
        self::assertFalse(is_user_member_of_blog($user->ID, $this->site), 'but it is no longer a member of this site');
        self::assertSame([$user->ID => 'remove_from_site'], $actions, 'the hook says what happened');
        $rows = self::rows((int) $done['id']);
        self::assertCount(1, $rows);
        self::assertSame('reverted', $rows[0]->status);
        self::assertSame(
            ['removed_from_site'],
            array_column($rows[0]->warnings, 'code'),
            'the job view says the account stays on the network',
        );
    }

    public function test_a_site_admin_creates_users_only_when_the_network_lets_them(): void
    {
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));
        $admin = $this->siteAdmin();
        $before = get_site_option('add_new_users');
        update_site_option('add_new_users', 0);
        try {
            wp_set_current_user($admin);
            self::assertFalse(current_user_can('create_users'));
            $job = $this->dryRun($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,author\n"));
            self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
            self::assertSame('user_not_allowed', self::rows((int) $job['id'])[0]->errors[0]['code'] ?? null);

            update_site_option('add_new_users', 1);
            $job = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,author\n"));
            self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        } finally {
            update_site_option('add_new_users', $before);
        }
    }

    /**
     * A new user on a network meets the network's sign-up rules, as core's Add New User screen and REST API check them
     * (`wpmu_validate_user_signup()`): a refused record fails with WordPress's first reason and nothing is created.
     */
    public function test_a_new_user_meets_the_network_sign_up_rules(): void
    {
        $template = $this->members('members-' . $this->run);
        $template['fields']['user_email'] = ['type' => 'text', 'from' => 'email'];
        $templateId = $this->saveTemplate('Members by email', $template);
        $banned = get_site_option('banned_email_domains');
        update_site_option('banned_email_domains', ['banned.test']);
        try {
            $job = $this->import($templateId, $this->upload(
                "sku,name,role,email\n"
                . "{$this->run}x1,Ann,author,{$this->run}x1@banned.test\n"
                . "{$this->run}-2,Bob,author,{$this->run}x2@example.com\n"
                . "{$this->run}x3,Cy,author,{$this->run}x3@example.com\n",
            ));
        } finally {
            update_site_option('banned_email_domains', $banned);
        }

        self::assertSame([1, 2], [$job['counters']['created'], $job['counters']['failed']], (string) wp_json_encode($job));
        $rows = self::rows((int) $job['id']);
        self::assertSame(
            ['field' => 'user_email', 'code' => 'user_signup_refused'],
            array_intersect_key($rows[0]->errors[0] ?? [], ['field' => 1, 'code' => 1]),
        );
        self::assertStringContainsString('email address', $rows[0]->errors[0]['message'] ?? '');
        self::assertSame(
            ['field' => 'user_login', 'code' => 'user_signup_refused'],
            array_intersect_key($rows[1]->errors[0] ?? [], ['field' => 1, 'code' => 1]),
        );
        self::assertSame(
            'Usernames can only contain lowercase letters (a-z) and numbers.',
            $rows[1]->errors[0]['message'] ?? null,
        );
        self::assertFalse(get_user_by('login', $this->run . 'x1'));
        self::assertFalse(get_user_by('email', $this->run . 'x2@example.com'));
        self::assertInstanceOf(\WP_User::class, get_user_by('login', $this->run . 'x3'));
    }

    /**
     * WordPress.org review, round 2 (Ruling B): on a network, an import or a rollback never changes a super admin,
     * whoever runs it.
     */
    public function test_super_admins_are_never_changed(): void
    {
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));
        $first = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,author\n"));
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);
        grant_super_admin($user->ID);
        try {
            $job = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Changed,author\n"));
            $rollback = self::rollback()->start((int) $first['id'], 'api');
            $done = $this->drive($rollback);
        } finally {
            revoke_super_admin($user->ID);
        }

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame(
            'The user running the import can\'t change a super admin of the network, so the record is not imported',
            self::rows((int) $job['id'])[0]->errors[0]['message'] ?? null,
        );
        self::assertSame(1, $done['counters']['failed'], (string) wp_json_encode($done));
        self::assertSame(
            'The user running the rollback can\'t change a super admin of the network, so the user is left as they are',
            self::rows((int) $done['id'])[0]->errors[0]['message'] ?? null,
        );
        self::assertSame('Ann', get_user_meta($user->ID, 'first_name', true));
        self::assertTrue(is_user_member_of_blog($user->ID, $this->site), 'still on the site');
    }

    public function test_a_site_admin_never_updates_a_network_account(): void
    {
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));
        $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,author\n"));
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);
        wp_set_current_user($this->siteAdmin());
        self::assertFalse(current_user_can('edit_user', $user->ID), 'editing a network account needs manage_network_users');

        $job = $this->dryRun($templateId, $this->upload("sku,name,role\n{$this->run}x1,Changed,author\n"));

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame(
            'The user running the import can\'t edit this user (edit_user), so the record is not imported',
            self::rows((int) $job['id'])[0]->errors[0]['message'] ?? null,
        );
        self::assertSame('Ann', get_user_meta($user->ID, 'first_name', true));
    }

    public function test_reimport_adds_a_removed_network_user_back_to_the_site(): void
    {
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));
        $job = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,author\n"));
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);
        self::runner()->runToEnd(self::rollback()->start((int) $job['id']));
        self::assertFalse(is_user_member_of_blog($user->ID, $this->site));

        $again = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Anna,editor\n"));

        self::assertSame('completed', $again['status'], (string) wp_json_encode($again));
        self::assertSame(1, $again['counters']['updated'] ?? 0, (string) wp_json_encode($again['counters']));
        self::assertSame(0, $again['counters']['created'] ?? 0);
        self::assertSame(0, $again['counters']['failed'] ?? 0);
        clean_user_cache($user->ID);
        self::assertTrue(is_user_member_of_blog($user->ID, $this->site), 'the user is back on the site');
        $back = new \WP_User($user->ID, '', $this->site);
        self::assertSame(['editor'], $back->roles, 'with the mapped role');
        self::assertSame('Anna', get_user_meta($user->ID, 'first_name', true), 'and updated');
        self::assertCount(1, get_users(['blog_id' => 0, 'login' => $this->run . 'x1', 'fields' => 'ID']));
    }

    public function test_a_failed_update_leaves_the_user_off_the_site(): void
    {
        $template = $this->members('members-' . $this->run);
        $template['fields']['user_email'] = ['type' => 'text', 'from' => 'email'];
        $templateId = $this->saveTemplate('Members', $template);
        $job = $this->import($templateId, $this->upload("sku,name,role,email\n{$this->run}x1,Ann,author,{$this->run}x1@example.com\n"));
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);
        self::runner()->runToEnd(self::rollback()->start((int) $job['id']));
        // Another account has the address the record now gives: WordPress refuses the update.
        $taken = (int) wpmu_create_user($this->run . 'x2', wp_generate_password(), $this->run . 'xtaken@example.com');
        self::assertGreaterThan(0, $taken);

        $again = $this->import($templateId, $this->upload("sku,name,role,email\n{$this->run}x1,Anna,editor,{$this->run}xtaken@example.com\n"));

        self::assertSame(1, $again['counters']['failed'] ?? 0, (string) wp_json_encode($again['counters']));
        clean_user_cache($user->ID);
        self::assertFalse(is_user_member_of_blog($user->ID, $this->site), 'not left on the site half written');
    }

    public function test_another_site_with_the_same_owner_string_never_takes_over_the_user(): void
    {
        // Site A (this test's site) imports a member under the owner `members-<run>`.
        $owner = 'members-' . $this->run;
        $templateId = $this->saveTemplate('Members', $this->members($owner));
        $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,editor\n"));
        $user = get_user_by('login', $this->run . 'x1');
        self::assertInstanceOf(\WP_User::class, $user);

        // Site B has a clone of the template (the same owner string) and the same record.
        $this->other = $this->newSite($this->run . 'b');
        switch_to_blog($this->other);
        (new Migrator(FLUX_IMPORTER_DB_VERSION))->run();
        $cloneId = $this->saveTemplate('Members', $this->members($owner));
        $job = $this->import($cloneId, $this->upload("sku,name,role\n{$this->run}x1,Mallory,administrator\n"));
        restore_current_blog();

        self::assertSame(1, $job['counters']['failed'] ?? 0, (string) wp_json_encode($job['counters']));
        self::assertSame(0, $job['counters']['updated'] ?? 0);
        clean_user_cache($user->ID);
        self::assertFalse(is_user_member_of_blog($user->ID, $this->other), 'site A\'s user is not added to site B');
        self::assertSame('Ann', get_user_meta($user->ID, 'first_name', true), 'nor changed');
        self::assertTrue(is_user_member_of_blog($user->ID, $this->site), 'and stays on site A');
    }

    public function test_a_network_user_another_owner_wrote_is_never_taken(): void
    {
        // Another site's import wrote a user with the same key under its own owner.
        $other = (int) wpmu_create_user($this->run . 'x1', wp_generate_password(), $this->run . 'x1@example.com');
        self::assertGreaterThan(0, $other);
        update_user_meta($other, Migrator::META_KEY, $this->run . 'x1');
        update_user_meta($other, Migrator::META_OWNER, 'someone-else');
        $templateId = $this->saveTemplate('Members', $this->members('members-' . $this->run));

        $job = $this->import($templateId, $this->upload("sku,name,role\n{$this->run}x1,Ann,editor\n"));

        self::assertSame(1, $job['counters']['failed'] ?? 0, (string) wp_json_encode($job['counters']));
        self::assertFalse(is_user_member_of_blog($other, $this->site), 'the other owner\'s user is not added');
        self::assertSame('', get_user_meta($other, 'first_name', true), 'nor changed');
    }

    /**
     * A template of users keyed by `sku`, with its owner.
     *
     * @return array<string, mixed>
     */
    public function test_capability_meta_of_any_site_is_refused(): void
    {
        global $wpdb;
        // This site's own key (wp_<id>_), the main site's (the base prefix) and another site's.
        $keys = [
            $wpdb->get_blog_prefix($this->site) . 'capabilities',
            $wpdb->base_prefix . 'capabilities',
            $wpdb->get_blog_prefix($this->site + 1000) . 'user_level',
            // As WordPress stores it: the backslash goes (Ruling 60).
            $wpdb->get_blog_prefix($this->site) . '\\capabilities',
        ];
        self::assertSame($wpdb->base_prefix . $this->site . '_capabilities', $keys[0]);
        foreach ($keys as $i => $key) {
            $template = $this->members('caps-' . $this->run . 'x' . $i);
            $template['fields']['meta:' . $key] = ['type' => 'json', 'expr' => '{"administrator": true}'];
            $created = $this->call('POST', '/templates', ['name' => 'Caps ' . $this->run . ' ' . $i, 'template' => $template]);
            self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
            self::assertSame(
                ['fields.meta:' . $key],
                array_map(static fn (string $p): string => strstr($p, ': ', true), $created->get_data()['check']['problems']),
            );
            $job = $this->call('POST', '/jobs', [
                'templateId' => $created->get_data()['template']['id'],
                'fileId' => $this->upload("sku,name,role\n{$this->run}xc{$i},Cap,editor\n"),
                'dryRun' => true,
            ]);
            self::assertSame([422, 'template_not_runnable'], [$job->get_status(), $job->get_data()['code'] ?? null]);
        }

        // A stored template that predates the check still writes nothing.
        $template = $this->members('caps-' . $this->run);
        $template['fields']['meta:' . $keys[0]] = ['type' => 'json', 'expr' => '{"administrator": true}'];
        $mapped = new \FluxImporter\Template\MappedRecord();
        $mapped->key = $this->run . 'xw';
        $mapped->fields = [
            'user_login' => $this->run . 'xw',
            'user_email' => $this->run . 'xw@example.com',
            'meta:' . $keys[0] => ['administrator' => true],
        ];
        $result = (new \FluxImporter\Importer\RecordWriter(new \FluxImporter\Importer\TermResolver(), []))->write(
            \FluxImporter\Template\Template::fromValidated(\FluxImporter\Expressions\JsonValue::decode((string) wp_json_encode($template))),
            $mapped,
            null,
            new \FluxImporter\Template\MapContext(),
        );
        self::assertSame('failed', $result->status);
        self::assertStringContainsString(': capability_meta: ', (string) $result->error);
        self::assertFalse(get_user_by('login', $this->run . 'xw'), 'no user is created');
    }

    public function test_look_alike_site_keys_never_reach_a_member_of_the_site(): void
    {
        global $wpdb;
        // An existing member of this site, so its capability row is there for a look-alike key to collate with.
        $member = wp_insert_user([
            'user_login' => $this->run . 'xm',
            'user_email' => $this->run . 'xm@example.com',
            'user_pass' => wp_generate_password(),
            'role' => 'subscriber',
        ]);
        self::assertIsInt($member);
        update_user_meta($member, Migrator::META_KEY, $this->run . 'xm');
        $real = $wpdb->get_blog_prefix($this->site) . 'capabilities';
        self::assertSame(['subscriber' => true], get_user_meta($member, $real, true));
        $arabic = strtr((string) $this->site, array_combine(
            array_map('strval', range(0, 9)),
            array_map(static fn (int $d): string => mb_chr(0x0660 + $d), range(0, 9)),
        ));
        $keys = [
            $wpdb->base_prefix . $arabic . '_capabilities', // Arabic-Indic digits
            $wpdb->base_prefix . $this->site . "\u{FF3F}capabilities", // a fullwidth low line
        ];
        foreach ($keys as $i => $key) {
            self::assertTrue(\FluxImporter\Template\WordPressSite::capabilityMeta($key), 'the database backstop: ' . $key);

            $template = $this->members('alike-' . $this->run . 'x' . $i);
            $template['fields']['meta:' . $key] = ['type' => 'json', 'expr' => '{"administrator": true}'];
            $created = $this->call('POST', '/templates', ['name' => 'Alike ' . $this->run . ' ' . $i, 'template' => $template]);
            self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
            self::assertSame(
                ['fields.meta:' . $key],
                array_map(static fn (string $p): string => strstr($p, ': ', true), $created->get_data()['check']['problems']),
            );

            // A stored template that predates the check, updating the member: refused before any write.
            $mapped = new \FluxImporter\Template\MappedRecord();
            $mapped->key = $this->run . 'xm';
            $mapped->fields = ['meta:' . $key => ['administrator' => true]];
            $result = (new \FluxImporter\Importer\RecordWriter(new \FluxImporter\Importer\TermResolver(), []))->write(
                \FluxImporter\Template\Template::fromValidated(\FluxImporter\Expressions\JsonValue::decode((string) wp_json_encode($template))),
                $mapped,
                $member,
                new \FluxImporter\Template\MapContext(),
            );
            self::assertSame('failed', $result->status);
            self::assertStringContainsString(': meta_key_invalid: ', (string) $result->error);
        }
        wp_cache_flush();
        self::assertSame(['subscriber' => true], get_user_meta($member, $real, true), 'the member is still a subscriber');
        self::assertFalse(user_can($member, 'manage_options'));
    }

    private function members(string $owner): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'rules'   => ['owner' => $owner],
            'fields'  => [
                'user_login' => ['type' => 'text', 'from' => 'sku'],
                'user_email' => ['type' => 'text', 'expr' => 'sku & "@example.com"'],
                'first_name' => ['type' => 'text', 'from' => 'name'],
                'role'       => ['type' => 'text', 'from' => 'role'],
            ],
        ];
    }

    /**
     * An administrator of the test's site who isn't a super admin.
     */
    private function siteAdmin(): int
    {
        $id = wpmu_create_user($this->run . 'xadmin', wp_generate_password(), $this->run . 'xadmin@example.com');
        self::assertIsInt($id);
        add_user_to_blog($this->site, $id, 'administrator');

        return $id;
    }

    /**
     * A new site of the network at the path `$name`.
     */
    private function newSite(string $name): int
    {
        $network = get_network();
        self::assertInstanceOf(\WP_Network::class, $network);
        $id = wp_insert_site([
            'domain'  => $network->domain,
            'path'    => $network->path . $name . '/',
            'title'   => $name,
            'user_id' => 1,
        ]);
        if (! is_int($id)) {
            throw new RuntimeException('The site was not created: ' . $id->get_error_message());
        }

        return $id;
    }

    private static function rollback(): Rollback
    {
        return Plugin::getInstance()->container()->get(Rollback::class);
    }
}
