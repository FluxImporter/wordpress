<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Multisite;

use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * `post_author` on a network (parity slice 11, spec D7): a user account belongs to the whole network, but a post is
 * credited only to a member of its own site. A network user who isn't one is `author_not_found`, by ID, login or email.
 *
 * Each test runs on a new site of its own, switched in. Making a site commits, so there is no transaction.
 */
final class NetworkAuthorsTest extends TestCase
{
    use JobFixtures;

    private int $site = 0;

    private string $run = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_multisite()) {
            self::markTestSkipped('Needs a multisite install: run `npm run test:wp:multisite`.');
        }
        $this->run = 'na' . bin2hex(random_bytes(3));
        $network = get_network();
        self::assertInstanceOf(\WP_Network::class, $network);
        $site = wp_insert_site([
            'domain' => $network->domain,
            'path' => $network->path . $this->run . '/',
            'title' => $this->run,
            'user_id' => 1,
        ]);
        if (! is_int($site)) {
            throw new RuntimeException('The site was not created: ' . $site->get_error_message());
        }
        $this->site = $site;
        switch_to_blog($this->site);
        (new Migrator(FLUX_IMPORTER_DB_VERSION))->run();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        while (ms_is_switched()) {
            restore_current_blog();
        }
        wp_set_current_user(0);
        if ($this->site > 0) {
            wp_delete_site($this->site);
        }
        require_once ABSPATH . 'wp-admin/includes/ms.php';
        foreach (get_users(['blog_id' => 0, 'search' => $this->run . '-*', 'fields' => 'ID']) as $user) {
            wpmu_delete_user((int) $user);
        }
        parent::tearDown();
    }

    public function test_a_network_user_who_is_not_a_member_is_not_found(): void
    {
        $member = $this->user('member');
        $outsider = $this->user('outsider');
        remove_user_from_blog($outsider, $this->site);
        self::assertFalse(is_user_member_of_blog($outsider, $this->site));
        $email = $this->run . '-outsider@example.test';
        $csv = "sku,name,author\n"
            . "{$this->run}-1,Member,{$this->run}-member\n"
            . "{$this->run}-2,By ID,{$outsider}\n"
            . "{$this->run}-3,By login,{$this->run}-outsider\n"
            . "{$this->run}-4,By email,{$email}\n";

        $job = $this->import($this->saveTemplate('Network authors', [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_author' => ['type' => 'text', 'from' => 'author'],
            ],
        ]), $this->upload($csv));

        self::assertSame([1, 3], [$job['counters']['created'], $job['counters']['failed']]);
        self::assertSame($member, (int) self::postFor($this->run . '-1')->post_author);
        $codes = array_map(static fn ($r): ?string => $r->errors[0]['code'] ?? null, array_slice(self::rows((int) $job['id']), 1));
        self::assertSame(['author_not_found', 'author_not_found', 'author_not_found'], $codes);
        self::assertFalse(is_user_member_of_blog($outsider, $this->site), 'the outsider is not added to the site');
    }

    private function user(string $name): int
    {
        $id = wp_insert_user([
            'user_login' => $this->run . '-' . $name,
            'user_email' => $this->run . '-' . $name . '@example.test',
            'user_pass' => wp_generate_password(),
            'role' => 'author',
        ]);
        self::assertIsInt($id);

        return $id;
    }
}
