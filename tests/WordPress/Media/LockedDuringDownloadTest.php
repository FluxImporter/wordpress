<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Task 24d fix round 1: the edit lock is checked on the plan the run writes, after its downloads, not only on the
 * plan made before them (EmDash checks at the write too, `engine/batch.ts`). A post that a download's time let someone
 * open, or that the plan only reaches once the download is done, is `locked` and not written.
 */
final class LockedDuringDownloadTest extends TestCase
{
    use JobFixtures;

    private ?MediaServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/img/red.png' => ['body' => MediaServer::png(200, 10, 10), 'headers' => ['Content-Type' => 'image/png']],
            '/img/blue.png' => ['body' => MediaServer::png(10, 10, 200), 'headers' => ['Content-Type' => 'image/png']],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
            $this->removeTempFiles();
        } finally {
            parent::tearDown();
        }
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
                'post_thumbnail' => ['type' => 'image', 'from' => 'photo'],
            ],
        ];
    }

    private function csv(string $key, string $name, string $path): string
    {
        return "sku,name,photo\n" . $key . ',' . $name . ',' . $this->server?->url($path) . "\n";
    }

    private static function editor(): int
    {
        $editor = wp_insert_user(['user_login' => 'download-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor']);
        self::assertIsInt($editor);

        return $editor;
    }

    /**
     * Runs `$during` once, while the run's download stores its attachment.
     */
    private static function duringDownload(callable $during): callable
    {
        $once = static function () use (&$once, $during): void {
            remove_action('add_attachment', $once);
            $during();
        };
        add_action('add_attachment', $once);

        return $once;
    }

    public function test_a_post_opened_while_its_image_downloads_is_locked(): void
    {
        $templateId = $this->saveTemplate('Locked during download', self::template());
        $this->import($templateId, $this->upload($this->csv('LD1', 'Lamp', '/img/red.png')));
        $post = self::postFor('LD1')->ID;
        $thumbnail = (int) get_post_thumbnail_id($post);
        $editor = self::editor();
        $saved = [];
        $track = static function (int $id) use (&$saved): void {
            $saved[] = $id;
        };

        // Not locked when the run plans the record; opened in the editor while the new image downloads.
        $hook = self::duringDownload(static fn () => update_post_meta($post, '_edit_lock', time() . ':' . $editor));
        add_action('save_post', $track);
        try {
            $job = $this->import($templateId, $this->upload($this->csv('LD1', 'Desk lamp', '/img/blue.png')));
        } finally {
            remove_action('save_post', $track);
            remove_action('add_attachment', $hook);
        }

        self::assertSame(1, $this->server?->hits('/img/blue.png'), 'the plan before the download wrote, so it downloaded');
        self::assertSame([1, 0], [$job['counters']['locked'], $job['counters']['updated']], (string) wp_json_encode($job));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame([RecordRow::LOCKED, 'update'], [$row->status, $row->action]);
        self::assertSame([['code' => 'locked', 'message' => JobRunner::LOCKED_MESSAGE]], $row->errors);
        self::assertNotContains($post, $saved, 'the post open in the editor is not written');
        self::assertSame(['Lamp', $thumbnail], [get_post($post)?->post_title, (int) get_post_thumbnail_id($post)]);

        // Closed again, the next run imports it with the image already downloaded.
        delete_post_meta($post, '_edit_lock');
        $again = $this->import($templateId, $this->upload($this->csv('LD1', 'Desk lamp', '/img/blue.png')));
        self::assertSame([0, 1], [$again['counters']['locked'], $again['counters']['updated']], (string) wp_json_encode($again));
        self::assertSame('Desk lamp', get_post($post)?->post_title);
        self::assertNotSame($thumbnail, (int) get_post_thumbnail_id($post));
        self::assertSame(1, $this->server?->hits('/img/blue.png'), 'the image is reused, not downloaded again');
    }

    public function test_a_create_the_download_turns_into_an_update_of_a_locked_post_is_locked(): void
    {
        $templateId = $this->saveTemplate('Becomes an update', self::template());
        $editor = self::editor();
        $made = 0;
        $saved = [];
        $track = static function (int $id) use (&$saved): void {
            $saved[] = $id;
        };

        // No post has the key when the run plans a create; while its image downloads, another import writes one, and
        // an editor opens it. The plan after the download is an update of that post.
        $hook = self::duringDownload(static function () use (&$made, &$saved, $editor): void {
            $made = (int) wp_insert_post([
                'post_type' => 'post',
                'post_status' => 'publish',
                'post_title' => 'Written meanwhile',
                'meta_input' => [Migrator::META_KEY => 'LD2'],
            ]);
            update_post_meta($made, '_edit_lock', time() . ':' . $editor);
            // Only the import's own saves count from here.
            $saved = [];
        });
        $dry = $this->dryRun($templateId, $this->upload($this->csv('LD2', 'Wall clock', '/img/red.png')));
        self::assertSame(1, $dry['counters']['created'], 'the dry run plans a create');
        add_action('save_post', $track);
        try {
            $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
            self::assertSame(201, $started->get_status());
            $job = $this->drive((int) $started->get_data()['id']);
        } finally {
            remove_action('save_post', $track);
            remove_action('add_attachment', $hook);
        }

        self::assertGreaterThan(0, $made);
        self::assertSame([1, 0, 0], [$job['counters']['locked'], $job['counters']['created'], $job['counters']['updated']], (string) wp_json_encode($job));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame([RecordRow::LOCKED, $made, 'update'], [$row->status, $row->entityId, $row->action]);
        self::assertNotContains($made, $saved, 'the post open in the editor is not written');
        self::assertSame('Written meanwhile', get_post($made)?->post_title);
        self::assertFalse(has_post_thumbnail($made));
    }

    public function test_an_unlocked_post_still_imports_with_its_image(): void
    {
        $templateId = $this->saveTemplate('Unlocked', self::template());
        $this->import($templateId, $this->upload($this->csv('LD3', 'Lamp', '/img/red.png')));
        $post = self::postFor('LD3')->ID;

        $job = $this->import($templateId, $this->upload($this->csv('LD3', 'Desk lamp', '/img/blue.png')));

        self::assertSame([0, 1], [$job['counters']['locked'], $job['counters']['updated']], (string) wp_json_encode($job));
        self::assertSame('Desk lamp', get_post($post)?->post_title);
        self::assertSame(1, $this->server?->hits('/img/blue.png'));
    }
}
