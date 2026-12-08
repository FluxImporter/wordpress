<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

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
    }

    protected function tearDown(): void
    {
        remove_role('flux_manager');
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
            'The role "administrator" can manage the site or its users, so an import can\'t give it',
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
