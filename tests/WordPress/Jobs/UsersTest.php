<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Destination\JournaledFieldInterface;
use FluxImporter\Destination\PrefixedFieldInterface;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Template;
use FluxImporter\Tests\WordPress\TestCase;
use WP_User;

/**
 * `role` (parity slice 11, spec D10): an existing role of the site, and never one that can manage the site or its
 * users, so a feed can't create administrators.
 */
final class UsersTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_role('flux_manager', 'Flux manager', ['read' => true, 'promote_users' => true]);
        add_role('flux_user_editor', 'Flux user editor', ['read' => true, 'edit_users' => true]);
        add_role('flux_networker', 'Flux networker', ['read' => true, 'manage_network_plugins' => true]);
        add_role('flux_reader', 'Flux reader', ['read' => true, 'edit_users' => false]);
        add_role('flux_installer', 'Flux installer', ['read' => true, 'install_plugins' => true]);
        add_role('flux_themer', 'Flux themer', ['read' => true, 'install_themes' => true]);
    }

    protected function tearDown(): void
    {
        foreach (['flux_manager', 'flux_user_editor', 'flux_networker', 'flux_reader', 'flux_installer', 'flux_themer'] as $role) {
            remove_role($role);
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_role_administrator_refused(): void
    {
        $csv = "sku,role\n"
            . "flux-u1,administrator\n"
            . "flux-u2,editor\n"
            . "flux-u3,flux_manager\n"
            . "flux-u4,overlord\n"
            . "flux-u5,  author  \n";

        $job = $this->import($this->saveTemplate('Members', self::template()), $this->upload($csv));

        self::assertSame([2, 3], [$job['counters']['created'], $job['counters']['failed']]);
        $rows = self::rows((int) $job['id']);
        self::assertSame(
            [['role', 'role_not_allowed'], ['role', 'role_not_allowed'], ['role', 'role_not_found']],
            [
                [$rows[0]->errors[0]['field'] ?? null, $rows[0]->errors[0]['code'] ?? null],
                [$rows[2]->errors[0]['field'] ?? null, $rows[2]->errors[0]['code'] ?? null],
                [$rows[3]->errors[0]['field'] ?? null, $rows[3]->errors[0]['code'] ?? null],
            ],
        );
        self::assertSame(
            'The role "administrator" can manage the site or its users (manage_options), so an import can\'t give it',
            $rows[0]->errors[0]['message'],
        );
        self::assertSame('"overlord" is not a role on this site', $rows[3]->errors[0]['message']);
        self::assertFalse(get_user_by('login', 'flux-u1'), 'no administrator is created');
        $editor = get_user_by('login', 'flux-u2');
        self::assertInstanceOf(WP_User::class, $editor);
        self::assertSame(['editor'], $editor->roles);
        $author = get_user_by('login', 'flux-u5');
        self::assertInstanceOf(WP_User::class, $author);
        self::assertSame(['author'], $author->roles, 'the role is trimmed');
    }

    public function test_roles_that_manage_users_or_the_network_are_refused(): void
    {
        $csv = "sku,role\nflux-w1,flux_user_editor\nflux-w2,flux_networker\nflux-w3,flux_reader\nflux-w4,editor\n"
            . "flux-w5,flux_installer\nflux-w6,flux_themer\n";

        $job = $this->import($this->saveTemplate('Members', self::template()), $this->upload($csv));

        self::assertSame([2, 4], [$job['counters']['created'], $job['counters']['failed']]);
        $rows = self::rows((int) $job['id']);
        self::assertSame(['role_not_allowed', 'role_not_allowed'], [$rows[0]->errors[0]['code'] ?? null, $rows[1]->errors[0]['code'] ?? null]);
        self::assertSame(
            'The role "flux_user_editor" can manage the site or its users (edit_users), so an import can\'t give it',
            $rows[0]->errors[0]['message'],
        );
        self::assertStringContainsString('(manage_network_plugins)', $rows[1]->errors[0]['message']);
        self::assertStringContainsString('(install_plugins)', $rows[4]->errors[0]['message'] ?? '', 'a role that runs code');
        self::assertStringContainsString('(install_themes)', $rows[5]->errors[0]['message'] ?? '');
        self::assertFalse(get_user_by('login', 'flux-w1'));
        self::assertInstanceOf(WP_User::class, get_user_by('login', 'flux-w3'), 'a capability set to false grants nothing');
    }

    public function test_capability_meta_is_refused_when_a_job_is_created(): void
    {
        global $wpdb;
        foreach (['capabilities', 'user_level'] as $name) {
            $template = self::template();
            $template['fields']['meta:' . $wpdb->base_prefix . $name] = ['type' => 'text', 'from' => 'role'];
            $created = $this->call('POST', '/templates', ['name' => 'Caps ' . $name, 'template' => $template]);
            self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
            self::assertSame(
                ['fields.meta:' . $wpdb->base_prefix . $name . ': "' . $wpdb->base_prefix . $name . '" holds a user\'s '
                    . 'roles and capabilities, so an import can\'t write it; map the role to role'],
                $created->get_data()['check']['problems'],
            );
            $job = $this->call('POST', '/jobs', [
                'templateId' => $created->get_data()['template']['id'],
                'fileId' => $this->upload("sku,role\nflux-c1,administrator\n"),
                'dryRun' => true,
            ]);
            self::assertSame([422, 'template_not_runnable'], [$job->get_status(), $job->get_data()['code'] ?? null]);
        }
        // An unprefixed key is no capability meta: WordPress reads only the prefixed ones.
        $plain = self::template();
        $plain['fields']['meta:capabilities'] = ['type' => 'text', 'from' => 'role'];
        $created = $this->call('POST', '/templates', ['name' => 'Caps plain', 'template' => $plain]);
        self::assertSame([], $created->get_data()['check']['problems']);
    }

    public function test_capability_meta_is_refused_at_write_time_too(): void
    {
        global $wpdb;
        $template = self::template();
        unset($template['fields']['role']);
        $key = strtoupper($wpdb->base_prefix) . 'Capabilities';
        $template['fields']['meta:' . $key] = ['type' => 'json', 'expr' => '{"administrator": true}'];
        $t = Template::fromValidated(JsonValue::decode((string) wp_json_encode($template)));
        $mapped = new MappedRecord();
        $mapped->key = 'flux-x1';
        $mapped->fields = ['user_login' => 'flux-x1', 'user_email' => 'flux-x1@example.test', 'meta:' . $key => ['administrator' => true]];
        $users = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");

        $result = (new RecordWriter(new TermResolver(), []))->write($t, $mapped, null, new MapContext());

        self::assertSame('failed', $result->status);
        self::assertStringStartsWith('meta:' . $key . ': capability_meta: ', (string) $result->error);
        self::assertSame($users, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"), 'nothing is written');
    }

    public function test_a_key_with_a_backslash_is_judged_as_stored(): void
    {
        global $wpdb;
        $template = self::template();
        $template['fields']['meta:' . $wpdb->base_prefix . '\capabilities'] = ['type' => 'json', 'expr' => '{"administrator": true}'];
        $created = $this->call('POST', '/templates', ['name' => 'Caps slash', 'template' => $template]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        self::assertSame(
            ['fields.meta:' . $wpdb->base_prefix . '\capabilities: "' . $wpdb->base_prefix . '\capabilities" would be '
                . 'stored as "' . $wpdb->base_prefix . 'capabilities": WordPress removes backslashes from meta keys; '
                . 'write it without them'],
            $created->get_data()['check']['problems'],
        );

        $users = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
        $crm = new class () implements PrefixedFieldInterface {
            /** @var list<string> */
            public array $written = [];

            public function entityTypes(): array
            {
                return ['user'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
                $this->written[] = $name;
            }
        };
        foreach (
            [
                'meta:' . $wpdb->base_prefix . '\capabilities' => 'meta_key_backslash',
                'meta:' . $wpdb->base_prefix . '\\\\user_level' => 'meta_key_backslash',
                'acf:' . $wpdb->base_prefix . '\capabilities' => 'meta_key_backslash',
                'crm:' . $wpdb->base_prefix . 'capabilities' => 'capability_meta',
                'crm:' . $wpdb->base_prefix . '\capabilities' => 'meta_key_backslash',
            ] as $key => $code
        ) {
            $result = $this->writeUser($key, ['crm' => $crm]);
            self::assertSame('failed', $result->status, $key);
            self::assertStringStartsWith($key . ': ' . $code . ': ', (string) $result->error, $key);
        }
        // A destination that names the meta keys it stores is judged by them too.
        $journaled = new class ($wpdb->base_prefix) implements JournaledFieldInterface {
            public function __construct(private readonly string $base)
            {
            }

            public function entityTypes(): array
            {
                return ['user'];
            }

            public function metaKeys(string $entity, string $name): array
            {
                return [$this->base . 'capabilities'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
            }
        };
        $result = $this->writeUser('perm:level', ['perm' => $journaled]);
        self::assertStringStartsWith('perm:level: capability_meta: ', (string) $result->error);
        self::assertSame($users, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"), 'nothing is written');
        self::assertSame([], $crm->written, 'the destination is never asked');

        // A plugin's own key that only looks like one holds no roles, and is written.
        $result = $this->writeUser('meta:' . $wpdb->base_prefix . 'myplugin_capabilities', []);
        self::assertSame('created', $result->status, (string) $result->error);
    }

    /**
     * Writes a new user through `RecordWriter` with one extra mapped key, as a stored template would.
     *
     * @param array<string, PrefixedFieldInterface> $prefixes
     */
    private function writeUser(string $key, array $prefixes): \FluxImporter\Importer\ImportResult
    {
        static $n = 0;
        $login = 'flux-s' . ++$n;
        $template = self::template();
        unset($template['fields']['role']);
        $template['fields'][$key] = ['type' => 'json', 'expr' => '{"administrator": true}'];
        $mapped = new MappedRecord();
        $mapped->key = $login;
        $mapped->fields = ['user_login' => $login, 'user_email' => $login . '@example.test', $key => ['administrator' => true]];

        return (new RecordWriter(new TermResolver(), $prefixes))->write(
            Template::fromValidated(JsonValue::decode((string) wp_json_encode($template))),
            $mapped,
            null,
            new MapContext(),
        );
    }

    public function test_a_user_meta_key_must_be_plain_ascii(): void
    {
        global $wpdb;
        $template = self::template();
        $template['fields']["meta:caf\u{00E9}_notes"] = ['type' => 'text', 'from' => 'role'];
        $template['fields']['meta:billing_phone-2'] = ['type' => 'text', 'from' => 'role'];
        $created = $this->call('POST', '/templates', ['name' => 'Ascii keys', 'template' => $template]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        self::assertSame(
            ["fields.meta:caf\u{00E9}_notes: \"caf\u{00E9}_notes\" isn't a key an import writes to a user: use letters a-z "
                . 'and A-Z, digits, "_" and "-" only'],
            $created->get_data()['check']['problems'],
            'the ordinary plugin key is fine',
        );

        $users = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
        $result = $this->writeUser("meta:caf\u{00E9}_notes", []);
        self::assertStringStartsWith("meta:caf\u{00E9}_notes: meta_key_invalid: ", (string) $result->error);
        self::assertSame($users, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"));
        $plain = $this->writeUser('meta:billing_phone-2', []);
        self::assertSame('created', $plain->status, (string) $plain->error);
    }

    public function test_an_existing_user_is_never_promoted(): void
    {
        $templateId = $this->saveTemplate('Members', self::template());
        $this->import($templateId, $this->upload("sku,role\nflux-u6,editor\n"));

        $job = $this->import($templateId, $this->upload("sku,role\nflux-u6,administrator\n"));

        self::assertSame(1, $job['counters']['failed']);
        $user = get_user_by('login', 'flux-u6');
        self::assertInstanceOf(WP_User::class, $user);
        self::assertSame(['editor'], $user->roles);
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
                'role' => ['type' => 'text', 'from' => 'role'],
            ],
        ];
    }
}
