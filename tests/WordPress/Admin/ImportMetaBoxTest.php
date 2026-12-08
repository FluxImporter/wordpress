<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Admin;

use FluxImporter\Admin\ImportMetaBox;
use FluxImporter\Plugin;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;
use WP_Post;

/**
 * The import meta box on a post's edit screen (WordPress Task 31; spec "Platform notes", item 9; EmDash Task 35's
 * entry panel): which template imported the post, its last run and that run's outcome, the run log, and "Re-import
 * this post", a dry run of the post's record alone from its source's last fetch.
 */
final class ImportMetaBoxTest extends TestCase
{
    use AdminFixtures;
    use JobFixtures {
        drive as private driveJob;
    }

    private ?LocalHttpServer $feed = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->loadAdmin();
        self::box()->register();
        global $wp_meta_boxes;
        $wp_meta_boxes = [];
    }

    protected function tearDown(): void
    {
        remove_action('add_meta_boxes', [self::box(), 'add']);
        remove_action('admin_post_' . ImportMetaBox::ACTION, [self::box(), 'handleReimport']);
        $this->unloadAdmin();
        $this->feed?->stop();
        $this->removeTempFiles();
        global $wp_meta_boxes;
        $wp_meta_boxes = [];
        parent::tearDown();
    }

    /**
     * Runs the job to its end, then pins its rows a second after the last run's. The box names the run that wrote the
     * post last (`updated_at`, whole seconds, as EmDash); the test's runs follow each other, and pinning says so
     * whatever the clock does (two runs in one second, or a clock that steps back, made this flaky).
     *
     * @return array<string, mixed>
     */
    private function drive(int $id): array
    {
        $job = $this->driveJob($id);
        self::pinRun($id);

        return $job;
    }

    private static function box(): ImportMetaBox
    {
        return Plugin::getInstance()->container()->get(ImportMetaBox::class);
    }

    private static function csv(string $prefix, int ...$numbers): string
    {
        $csv = "sku,name,price\n";
        foreach ($numbers as $n) {
            $csv .= sprintf("%s%d,Item %d,%d\n", $prefix, $n, $n, $n);
        }

        return $csv;
    }

    /**
     * @return array<string, mixed>
     */
    private static function ownedTemplate(string $owner): array
    {
        return ['rules' => ['owner' => $owner]] + self::postsTemplate();
    }

    /**
     * Whether `add_meta_boxes` added the box for the post.
     */
    private static function added(WP_Post $post): bool
    {
        global $wp_meta_boxes;
        $wp_meta_boxes = [];
        do_action('add_meta_boxes', $post->post_type, $post);

        return isset($wp_meta_boxes[$post->post_type]['side']['default'][ImportMetaBox::ID]);
    }

    /**
     * A saved URL source on a local feed serving `$csv`, fetched once. Returns its id.
     */
    private function source(string $name, string $csv): string
    {
        $this->feed = LocalHttpServer::start($csv, ['Content-Type' => 'text/csv']);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => $name,
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        $this->fetch((string) $source['id']);

        return (string) $source['id'];
    }

    private function fetch(string $sourceId): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $fetched = $this->call('POST', '/sources/' . $sourceId . '/fetch');
            self::assertSame(200, $fetched->get_status(), (string) wp_json_encode($fetched->get_data()));
            if (true === $fetched->get_data()['done']) {
                return;
            }
        }
        self::fail('The fetch never ended');
    }

    /**
     * The real import of the source's latest fetch, made as the Jobs tab makes it.
     *
     * @return array<string, mixed>
     */
    private function importSource(string $templateId, string $sourceId): array
    {
        $created = $this->call('POST', '/jobs', ['templateId' => $templateId, 'sourceId' => $sourceId, 'dryRun' => true]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $dry = $this->drive((int) $created->get_data()['id']);
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));

        return $this->drive((int) $started->get_data()['id']);
    }

    private static function jobCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}fluximporter_jobs"); // phpcs:ignore WordPress.DB
    }

    /**
     * Calls the re-import action as `admin-post.php` would, with the query `$query`.
     *
     * @param array<string, string> $query
     */
    private function reimport(array $query): string
    {
        $_GET = $query;
        $_REQUEST = $query;

        return self::answerOf(static fn () => self::box()->handleReimport());
    }

    public function test_shows_owner_last_job_status_and_log_link(): void
    {
        $templateId = $this->saveTemplate('Shop feed', self::ownedTemplate('shop-box'));
        $first = $this->import($templateId, $this->upload(self::csv('MB', 1, 2)));
        $post = self::postFor('MB1');
        self::assertTrue(self::added($post), 'the box shows on a post the template owns');

        $html = self::printed(static fn () => self::box()->render($post));
        self::assertMatchesRegularExpression(
            '/Imported by Shop feed, last run Today \d\d:\d\d UTC · <span class="flux-importer-status is-created">Created<\/span>/u',
            $html,
        );
        self::assertStringContainsString('Record key', $html);
        self::assertStringContainsString('<code>MB1</code>', $html);
        self::assertStringContainsString(
            'href="' . esc_url(admin_url('admin.php?page=flux-importer&tab=jobs&job=' . $first['id'])) . '"',
            $html,
        );
        self::assertStringContainsString('Open the run log', $html);
        // An uploaded file can't be read again: no re-import, and the box says why.
        self::assertStringNotContainsString('Re-import this post', $html);
        self::assertStringContainsString('Re-import needs a saved source, and this post came from an uploaded file.', $html);

        // The next import leaves it as it is: that run is the last.
        $second = $this->import($templateId, $this->upload(self::csv('MB', 1, 2)));
        // A dry run writes nothing, so it never counts.
        $this->dryRun($templateId, $this->upload(self::csv('MB', 1, 2)));
        $html = self::printed(static fn () => self::box()->render($post));
        self::assertMatchesRegularExpression('/last run Today \d\d:\d\d UTC · <span class="flux-importer-status is-unchanged">Unchanged<\/span>/u', $html);
        self::assertStringContainsString('job=' . $second['id'] . '"', $html);

        // A one-off import (no saved template), then a deleted template, say so.
        $oneOff = $this->call('POST', '/jobs', [
            'template' => self::ownedTemplate('shop-box'),
            'fileId'   => $this->upload(self::csv('MB', 1, 2, 3)),
            'dryRun'   => true,
        ]);
        self::assertSame(201, $oneOff->get_status(), (string) wp_json_encode($oneOff->get_data()));
        $dry = $this->drive((int) $oneOff->get_data()['id']);
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        $this->drive((int) $started->get_data()['id']);
        $html = self::printed(static fn () => self::box()->render($post));
        self::assertMatchesRegularExpression('/Imported by a one-off import, last run Today \d\d:\d\d UTC · <span class="flux-importer-status is-unchanged">Unchanged<\/span>/u', $html);

        $this->import($templateId, $this->upload(self::csv('MB', 1)));
        $templates = Plugin::getInstance()->container()->get(TemplateRepository::class);
        self::assertTrue($templates->delete($templateId, (int) $templates->find($templateId)['revision']));
        $html = self::printed(static fn () => self::box()->render($post));
        self::assertMatchesRegularExpression('/Imported by a deleted template, last run Today \d\d:\d\d UTC/u', $html);
    }

    public function test_hidden_for_posts_flux_does_not_own(): void
    {
        $own = wp_insert_post(['post_title' => 'Written by hand', 'post_status' => 'publish']);
        self::assertIsInt($own);
        self::assertFalse(self::added(get_post($own)), 'a post Flux never wrote');

        // A template without rules.owner stamps no owner: its posts aren't Flux's to show.
        $unowned = $this->saveTemplate('No owner');
        $this->import($unowned, $this->upload(self::csv('NO', 1)));
        self::assertFalse(self::added(self::postFor('NO1')));

        // An owned post, seen by someone who can't manage the importer.
        $templateId = $this->saveTemplate('Owner box', self::ownedTemplate('owner-box'));
        $this->import($templateId, $this->upload(self::csv('OB', 1)));
        $post = self::postFor('OB1');
        self::assertTrue(self::added($post));
        $editor = wp_insert_user(['user_login' => 'box-editor', 'user_pass' => 'x', 'role' => 'editor']);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        self::assertFalse(self::added($post), 'an editor without manage_options sees no box');
    }

    public function test_says_why_when_retention_removed_the_logs(): void
    {
        $post = wp_insert_post(['post_title' => 'Logs gone', 'post_status' => 'publish']);
        self::assertIsInt($post);
        // Flux's post, whose import retention has deleted with its rows.
        add_post_meta($post, '_flux_importer_id', 'logs-gone');
        $html = self::printed(static fn () => self::box()->render(get_post($post)));
        self::assertStringContainsString(
            'No import of this post is on record. Import logs are deleted after 30 days.',
            $html,
        );
        self::assertStringNotContainsString('Re-import this post', $html);
    }

    public function test_reimport_starts_dry_run_with_only_key(): void
    {
        $templateId = $this->saveTemplate('Re-import box', self::ownedTemplate('reimport-box'));
        $sourceId = $this->source('Re-import box feed', self::csv('RB', 1, 2, 3));
        $import = $this->importSource($templateId, $sourceId);
        self::assertSame(3, $import['counters']['created']);
        $post = self::postFor('RB2');

        $html = self::printed(static fn () => self::box()->render($post));
        self::assertStringContainsString('Re-import this post', $html);
        $nonce = wp_create_nonce(ImportMetaBox::ACTION . '_' . $post->ID);
        $link = add_query_arg(
            ['action' => ImportMetaBox::ACTION, 'post' => $post->ID, '_wpnonce' => $nonce],
            admin_url('admin-post.php'),
        );
        self::assertStringContainsString('href="' . esc_url($link) . '"', $html);

        $hits = $this->feed?->hits();
        $before = self::jobCount();
        $answer = $this->reimport(['action' => ImportMetaBox::ACTION, 'post' => (string) $post->ID, '_wpnonce' => $nonce]);
        self::assertSame($before + 1, self::jobCount(), 'one dry run');
        self::assertMatchesRegularExpression('/^redirect:.*admin\.php\?page=flux-importer&tab=jobs&plan=(\d+)$/', $answer);
        $dryId = (int) substr($answer, (int) strrpos($answer, '=') + 1);
        $dry = self::runner()->get($dryId);
        self::assertIsArray($dry);
        self::assertSame(
            [true, 'RB2', $templateId, 'source', $sourceId],
            [$dry['dryRun'], $dry['onlyKey'], $dry['templateId'], $dry['source']['kind'], $dry['source']['id']],
        );
        $done = $this->drive($dryId);
        self::assertSame(['completed', 1], [$done['status'], $done['counters']['unchanged']]);
        self::assertSame(['RB2'], array_map(static fn ($r): ?string => $r->sourceKey, self::rows($dryId)));
        self::assertSame($hits, $this->feed?->hits(), 'it read the last fetch: no request to the source');

        // After a rollback, the box shows the rollback, and a re-import reads the source of the import it undid.
        $this->feed?->serve("sku,name,price\nRB1,Item 1,1\nRB2,Item 2 changed,2\nRB3,Item 3,3\n");
        $this->fetch($sourceId);
        $update = $this->importSource($templateId, $sourceId);
        self::assertSame(1, $update['counters']['updated']);
        $rollback = $this->call('POST', '/jobs/' . $update['id'] . '/rollback');
        self::assertSame(201, $rollback->get_status(), (string) wp_json_encode($rollback->get_data()));
        $this->drive((int) $rollback->get_data()['id']);
        $html = self::printed(static fn () => self::box()->render($post));
        self::assertMatchesRegularExpression('/last run Today \d\d:\d\d UTC · <span class="flux-importer-status is-reverted">Reverted<\/span>/u', $html);
        self::assertStringContainsString('job=' . $rollback->get_data()['id'] . '"', $html);
        $answer = $this->reimport(['action' => ImportMetaBox::ACTION, 'post' => (string) $post->ID, '_wpnonce' => $nonce]);
        $again = self::runner()->get((int) substr($answer, (int) strrpos($answer, '=') + 1));
        self::assertIsArray($again);
        self::assertSame([true, 'RB2', $sourceId], [$again['dryRun'], $again['onlyKey'], $again['source']['id']]);
    }

    public function test_reimport_needs_nonce_and_capability(): void
    {
        $templateId = $this->saveTemplate('Re-import guard', self::ownedTemplate('reimport-guard'));
        $sourceId = $this->source('Re-import guard feed', self::csv('RG', 1));
        $this->importSource($templateId, $sourceId);
        $post = self::postFor('RG1');
        $before = self::jobCount();
        $action = ImportMetaBox::ACTION;

        // No nonce, a wrong one, and another post's: refused.
        self::assertStringStartsWith('die:403', $this->reimport(['action' => $action, 'post' => (string) $post->ID]));
        self::assertStringStartsWith(
            'die:403',
            $this->reimport(['action' => $action, 'post' => (string) $post->ID, '_wpnonce' => 'nope']),
        );
        self::assertStringStartsWith('die:403', $this->reimport([
            'action'   => $action,
            'post'     => (string) $post->ID,
            '_wpnonce' => wp_create_nonce($action . '_' . ($post->ID + 1)),
        ]));

        // An editor with a valid nonce of their own: no manage_options, no dry run.
        $editor = wp_insert_user(['user_login' => 'reimport-editor', 'user_pass' => 'x', 'role' => 'editor']);
        self::assertIsInt($editor);
        wp_set_current_user($editor);
        self::assertStringStartsWith('die:403', $this->reimport([
            'action'   => $action,
            'post'     => (string) $post->ID,
            '_wpnonce' => wp_create_nonce($action . '_' . $post->ID),
        ]));
        self::assertSame($before, self::jobCount(), 'nothing was started');

        // A post Flux doesn't own: back to the post, with the reason, and no job.
        wp_set_current_user(1);
        $plain = wp_insert_post(['post_title' => 'Plain', 'post_status' => 'publish']);
        self::assertIsInt($plain);
        $answer = $this->reimport([
            'action'   => $action,
            'post'     => (string) $plain,
            '_wpnonce' => wp_create_nonce($action . '_' . $plain),
        ]);
        self::assertStringStartsWith('redirect:', $answer);
        self::assertStringContainsString('post=' . $plain, $answer);
        self::assertStringContainsString(ImportMetaBox::FAILED_ARG . '=1', $answer);
        self::assertSame($before, self::jobCount());
        $_GET = [ImportMetaBox::FAILED_ARG => '1'];
        $html = self::printed(static fn () => self::box()->render(get_post($post->ID)));
        self::assertStringNotContainsString('role="alert"', $html, 'the reason shows on its own post only');
    }
}
