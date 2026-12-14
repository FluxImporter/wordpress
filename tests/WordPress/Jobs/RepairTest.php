<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * A step killed while it writes a record (spec J10): the next step finishes that record, whatever the template's
 * `rules.mode` and whichever entity it writes, and the entity ends with its key, meta and fingerprints.
 */
final class RepairTest extends TestCase
{
    /** On a network's main site, as `TestCase` does for this process: the single-site suite's logins. */
    private const SINGLE_SITE_SIGNUP = 'add_filter("wpmu_validate_user_signup", function ($r) {'
        . ' $r["errors"] = new WP_Error(); return $r; });';

    use JobFixtures;

    /** @var list<callable(): void> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $undo) {
            $undo();
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_a_create_mode_write_killed_after_the_insert_is_finished_on_resume(): void
    {
        $prefix = 'create-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $template = self::postsTemplate();
        $template['rules'] = ['mode' => 'create'];
        $id = $this->committedJob($prefix, 4, $template);

        // The process dies inside the third record's write: the post and its key are saved, its meta is not.
        $out = self::child(sprintf(
            '$n = 0; add_action("save_post", function () use (&$n) { if (3 === ++$n) { echo "killed"; exit(1); } });'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $post = self::postFor($prefix . '-3')->ID;
        self::assertSame('', get_post_meta($post, 'price', true), 'the kill came before the meta');

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status']);
        self::assertSame([4, 0, 0], [$job['counters']['created'], $job['counters']['unchanged'], $job['counters']['failed']]);
        self::assertSame('3', get_post_meta($post, 'price', true), 'the meta arrived on resume');
        self::assertIsArray(get_post_meta($post, Fingerprints::META_KEY, true));
        $row = self::rows($id)[2];
        self::assertSame([RecordRow::CREATED, $post, []], [$row->status, $row->entityId, $row->warnings]);
        self::assertCount(1, self::postsFor($prefix . '-3'));
    }

    public function test_a_user_write_killed_after_the_insert_is_finished_on_resume(): void
    {
        $prefix = 'user-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 3, self::usersTemplate());

        // The process dies when WordPress announces the second user: after the insert and its meta. It runs as the
        // administrator, as a job's step does in the background (RunnerJobs), since importing users takes their
        // capabilities.
        $out = self::child(sprintf(
            '$n = 0; add_action("user_register", function () use (&$n) { if (2 === ++$n) { echo "killed"; exit(1); } });'
            . ' wp_set_current_user(1); ' . self::SINGLE_SITE_SIGNUP . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status'], (string) wp_json_encode(self::rows($id)[1]->errors));
        self::assertSame([3, 0], [$job['counters']['created'], $job['counters']['failed']]);
        $user = get_user_by('login', $prefix . '-2');
        self::assertInstanceOf(\WP_User::class, $user);
        self::assertSame($prefix . '-2', get_user_meta($user->ID, '_flux_importer_key', true));
        self::assertSame('2', get_user_meta($user->ID, 'price', true));
        self::assertSame(RecordRow::CREATED, self::rows($id)[1]->status);
    }

    public function test_a_user_killed_before_its_key_was_written_is_adopted_by_its_login(): void
    {
        $prefix = 'adopt-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 2, self::usersTemplate());

        // The process dies after the user row is inserted and before any of its meta is.
        $out = self::child(sprintf(
            'add_filter("insert_custom_user_meta", function ($meta, $user, $update) { if (! $update && str_ends_with($user->user_login, "-2")) { echo "killed"; exit(1); } return $meta; }, 10, 3);'
            . ' wp_set_current_user(1); ' . self::SINGLE_SITE_SIGNUP . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $user = get_user_by('login', $prefix . '-2');
        self::assertInstanceOf(\WP_User::class, $user);
        self::assertSame('', get_user_meta($user->ID, '_flux_importer_key', true));

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status'], (string) wp_json_encode(self::rows($id)[1]->errors));
        self::assertSame([2, 0], [$job['counters']['created'], $job['counters']['failed']]);
        self::assertSame($prefix . '-2', get_user_meta($user->ID, '_flux_importer_key', true));
        self::assertSame([RecordRow::CREATED, $user->ID], [self::rows($id)[1]->status, self::rows($id)[1]->entityId]);
    }

    public function test_a_term_write_killed_after_the_insert_is_finished_on_resume(): void
    {
        $prefix = 'term-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 3, self::termsTemplate());

        // The process dies when WordPress announces the second term.
        $out = self::child(sprintf(
            '$n = 0; add_action("created_term", function () use (&$n) { if (2 === ++$n) { echo "killed"; exit(1); } });'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status'], (string) wp_json_encode(self::rows($id)[1]->errors));
        self::assertSame([3, 0], [$job['counters']['created'], $job['counters']['failed']]);
        $term = get_term_by('name', $prefix . ' 2', 'category');
        self::assertInstanceOf(\WP_Term::class, $term);
        self::assertSame($prefix . '-2', get_term_meta($term->term_id, '_flux_importer_key', true));
        self::assertSame('2', get_term_meta($term->term_id, 'price', true));
    }

    public function test_a_term_killed_before_its_key_was_written_is_adopted_by_its_name(): void
    {
        $prefix = 'tadopt-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 2, self::termsTemplate());

        // The process dies after the term row is inserted and before WordPress announces it.
        $out = self::child(sprintf(
            'add_filter("wp_insert_term_duplicate_term_check", function ($dup, $term) { if (str_ends_with($term, " 2")) { echo "killed"; exit(1); } return $dup; }, 10, 2);'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $term = get_term_by('name', $prefix . ' 2', 'category');
        self::assertInstanceOf(\WP_Term::class, $term);
        self::assertSame('', get_term_meta($term->term_id, '_flux_importer_key', true));

        $job = self::runner()->runToEnd($id);

        self::assertSame('completed', $job['status'], (string) wp_json_encode(self::rows($id)[1]->errors));
        self::assertSame([2, 0], [$job['counters']['created'], $job['counters']['failed']]);
        self::assertSame($prefix . '-2', get_term_meta($term->term_id, '_flux_importer_key', true));
        self::assertSame($term->term_id, self::rows($id)[1]->entityId);
    }

    public function test_a_user_that_existed_before_the_write_is_never_adopted(): void
    {
        $prefix = 'noadopt-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(\WP_User::class, $admin);
        $this->cleanup[] = static function () use ($admin): void {
            delete_user_meta($admin->ID, '_flux_importer_key');
            delete_user_meta($admin->ID, 'price');
            delete_user_meta($admin->ID, '_flux_importer_fp');
        };
        $id = self::runner()->create(
            $this->saveTemplate($prefix, self::usersTemplate()),
            new \FluxImporter\Jobs\JobSource(\FluxImporter\Jobs\JobSource::FILE, $this->tempFile("sku,name,price\nadmin,Admin,5\n")),
            ['origin' => 'cli'],
        );

        // The process dies inside wp_insert_user(), before it looked the login up: nothing was inserted.
        $out = self::child(sprintf(
            'add_filter("pre_user_login", function ($login) { echo "killed"; exit(1); });'
            . ' wp_set_current_user(1); ' . self::SINGLE_SITE_SIGNUP . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);

        $job = self::runner()->runToEnd($id);

        self::assertSame([0, 1], [$job['counters']['created'], $job['counters']['failed']]);
        $row = self::rows($id)[0];
        self::assertSame('entity_predates_write', $row->errors[0]['code'] ?? null, (string) wp_json_encode($row->errors));
        self::assertSame('', get_user_meta($admin->ID, '_flux_importer_key', true), 'the site\'s admin is left alone');
        self::assertSame('', get_user_meta($admin->ID, 'price', true));
    }

    public function test_a_user_signed_up_long_after_the_write_began_is_never_adopted(): void
    {
        $prefix = 'late-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $login = $prefix . '-1';
        $id = self::runner()->create(
            $this->saveTemplate($prefix, self::usersTemplate()),
            new \FluxImporter\Jobs\JobSource(\FluxImporter\Jobs\JobSource::FILE, $this->tempFile("sku,name,price\n{$login},Late,5\n")),
            ['origin' => 'cli'],
        );

        // Killed before the insert; the job then sits while someone signs up with the feed's login an hour later.
        $out = self::child(sprintf(
            'add_filter("pre_user_login", function ($login) { echo "killed"; exit(1); });'
            . ' wp_set_current_user(1); ' . self::SINGLE_SITE_SIGNUP . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $late = wp_insert_user([
            'user_login' => $login,
            'user_pass' => 'their-own-1',
            'user_registered' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS),
        ]);
        self::assertIsInt($late);

        $job = self::runner()->runToEnd($id);

        self::assertSame([0, 1], [$job['counters']['created'], $job['counters']['failed']]);
        $row = self::rows($id)[0];
        self::assertSame('entity_not_from_write', $row->errors[0]['code'] ?? null, (string) wp_json_encode($row->errors));
        self::assertSame('', get_user_meta($late, '_flux_importer_key', true), 'the later account is left alone');
        self::assertSame('', get_user_meta($late, 'price', true));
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
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function termsTemplate(): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'term', 'taxonomy' => 'category'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'name'       => ['type' => 'text', 'from' => 'name'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
        ];
    }
}
