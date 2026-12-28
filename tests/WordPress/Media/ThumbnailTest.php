<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Plugin;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The featured image (parity slice 9, spec I1-I3, I12, I13, I16; template-format.md §3 `post_thumbnail`): an `image`
 * mapping sets it, an empty value removes it, other types and post types without thumbnails are refused, it is
 * journalled for rollback, and an unchanged feed downloads nothing.
 */
final class ThumbnailTest extends TestCase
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
            // Always, so a failure above never leaves the test's transaction open.
            parent::tearDown();
        }
    }

    /**
     * @param  array<string, mixed> $thumbnail
     * @return array<string, mixed>
     */
    private static function template(array $thumbnail = [], string $postType = 'post'): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => $postType],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_thumbnail' => $thumbnail + ['type' => 'image', 'from' => 'photo', 'alt' => ['from' => 'alt']],
            ],
        ];
    }

    private function csv(string $key, string $path, string $alt = ''): string
    {
        $url = '' === $path ? '' : $this->server?->url($path);

        return "sku,name,photo,alt\n" . $key . ',Lamp ' . $key . ',' . $url . ',' . $alt . "\n";
    }

    public function test_image_mapping_sets_post_thumbnail(): void
    {
        $templateId = $this->saveTemplate('Thumbnail set', self::template());
        $csv = $this->csv('TS1', '/img/red.png', 'A red lamp');

        $dry = $this->dryRun($templateId, $this->upload($csv));
        $planned = self::rows((int) $dry['id'])[0];
        self::assertContains(
            ['field' => 'post_thumbnail', 'before' => null, 'after' => 'new media from ' . $this->server?->url('/img/red.png')],
            $planned->changes,
        );

        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(['completed', 1], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        $post = self::postFor('TS1');
        $thumbnail = (int) get_post_thumbnail_id($post);
        self::assertGreaterThan(0, $thumbnail);
        self::assertSame('attachment', get_post_type($thumbnail));
        self::assertSame($post->ID, get_post($thumbnail)?->post_parent, 'the post is the attachment\'s parent');
        self::assertSame('A red lamp', get_post_meta($thumbnail, '_wp_attachment_image_alt', true));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(RecordRow::CREATED, $row->status);
        self::assertContains(['field' => 'post_thumbnail', 'before' => null, 'after' => $thumbnail], $row->changes);
    }

    public function test_empty_value_removes_thumbnail(): void
    {
        $templateId = $this->saveTemplate('Thumbnail removed', self::template());
        $this->import($templateId, $this->upload($this->csv('TE1', '/img/red.png')));
        $post = self::postFor('TE1');
        $thumbnail = (int) get_post_thumbnail_id($post);
        self::assertGreaterThan(0, $thumbnail);

        $job = $this->import($templateId, $this->upload($this->csv('TE1', '')));

        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertFalse(has_post_thumbnail($post->ID));
        self::assertSame(
            [['field' => 'post_thumbnail', 'before' => $thumbnail, 'after' => null]],
            self::rows((int) $job['id'])[0]->changes,
        );
    }

    public function test_non_image_type_on_post_thumbnail_refused(): void
    {
        $validator = new TemplateValidator();
        foreach (['file', 'text'] as $type) {
            $template = self::template(['type' => $type]);
            if ('text' === $type) {
                unset($template['fields']['post_thumbnail']['alt']);
            }
            $problems = array_map(static fn ($p): string => $p->path, $validator->validate($template));
            self::assertContains('fields.post_thumbnail.type', $problems, $type);
        }

        $saved = $this->call('POST', '/templates', ['name' => 'Thumbnail file', 'template' => self::template(['type' => 'file'])]);
        self::assertSame(400, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        self::assertSame('invalid_template', $saved->get_data()['code']);
        $problems = implode("\n", (array) ($saved->get_data()['data']['problems'] ?? []));
        self::assertStringContainsString('fields.post_thumbnail.type: post_thumbnail takes only an image mapping', $problems);
    }

    public function test_post_type_without_thumbnail_support_refused(): void
    {
        register_post_type('flux_no_thumb', ['public' => true, 'supports' => ['title', 'editor']]);
        try {
            $templateId = $this->saveTemplate('No thumbnails', self::template([], 'flux_no_thumb'));
            $created = $this->call('POST', '/jobs', [
                'templateId' => $templateId,
                'fileId' => $this->upload($this->csv('NT1', '/img/red.png')),
                'dryRun' => true,
            ]);

            self::assertSame(422, $created->get_status(), (string) wp_json_encode($created->get_data()));
            self::assertSame('template_not_runnable', $created->get_data()['code']);
            $problems = $created->get_data()['data']['problems'];
            self::assertSame('fields.post_thumbnail', $problems[0]['path']);
            self::assertSame('thumbnail_not_supported', $problems[0]['code']);
            self::assertSame(0, $this->server?->hits());
        } finally {
            unregister_post_type('flux_no_thumb');
        }
    }

    public function test_rollback_restores_previous_thumbnail(): void
    {
        $templateId = $this->saveTemplate('Thumbnail rollback', self::template());
        $this->import($templateId, $this->upload($this->csv('TR1', '/img/red.png')));
        $post = self::postFor('TR1');
        $red = (int) get_post_thumbnail_id($post);
        $job = $this->import($templateId, $this->upload($this->csv('TR1', '/img/blue.png')));
        $blue = (int) get_post_thumbnail_id($post->ID);
        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertNotSame($red, $blue);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $plan = $rollback->plan((int) $job['id']);
        self::assertSame([1, 1], [$plan->toRestore, $plan->toDelete], 'the post restored, its new image deleted');
        $done = self::runner()->runToEnd($rollback->start((int) $job['id']));

        self::assertSame('completed', $done['status'], (string) wp_json_encode($done));
        self::assertSame($red, (int) get_post_thumbnail_id($post->ID), 'the previous featured image is back');
        self::assertNull(get_post($blue), 'the attachment the import created, now unused, is deleted');
        self::assertInstanceOf(\WP_Post::class, get_post($red));
    }

    public function test_unchanged_image_keeps_thumbnail_without_download(): void
    {
        $templateId = $this->saveTemplate('Thumbnail unchanged', self::template());
        $csv = $this->csv('TU1', '/img/red.png');
        $this->dryRun($templateId, $this->upload($csv));
        self::assertSame(0, $this->server?->hits(), 'a dry run downloads nothing');

        $this->import($templateId, $this->upload($csv));
        $thumbnail = (int) get_post_thumbnail_id(self::postFor('TU1'));
        self::assertSame(1, $this->server?->hits());

        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(1, $job['counters']['unchanged'], (string) wp_json_encode($job));
        self::assertSame(1, $this->server?->hits(), 'nothing is downloaded again');
        self::assertSame($thumbnail, (int) get_post_thumbnail_id(self::postFor('TU1')));
    }

    public function test_rollback_of_a_create_trashes_the_post_and_deletes_its_image(): void
    {
        $templateId = $this->saveTemplate('Thumbnail create rollback', self::template());
        $job = $this->import($templateId, $this->upload($this->csv('TC1', '/img/red.png')));
        $post = self::postFor('TC1')->ID;
        $image = (int) get_post_thumbnail_id($post);
        self::assertSame($post, get_post($image)?->post_parent);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $plan = $rollback->plan((int) $job['id']);
        self::assertSame([2, 0], [$plan->toDelete, $plan->kept], 'its own image is not built on the post');
        $done = self::runner()->runToEnd($rollback->start((int) $job['id']));

        self::assertSame(['completed', 2], [$done['status'], $done['counters']['reverted']], (string) wp_json_encode($done));
        self::assertSame('trash', get_post_status($post));
        self::assertNull(get_post($image), 'the image the import stored for it is deleted');
    }

    public function test_rollback_keeps_an_image_used_elsewhere(): void
    {
        $templateId = $this->saveTemplate('Thumbnail shared rollback', self::template());
        $job = $this->import($templateId, $this->upload($this->csv('TK1', '/img/red.png')));
        $image = (int) get_post_thumbnail_id(self::postFor('TK1'));
        $other = self::factoryPost('Someone else\'s');
        set_post_thumbnail($other, $image);

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $done = self::runner()->runToEnd($rollback->start((int) $job['id']));

        self::assertSame('completed', $done['status']);
        self::assertInstanceOf(\WP_Post::class, get_post($image), 'another post shows it');
        $rows = self::rows((int) $done['id']);
        $kept = array_values(array_filter($rows, static fn (RecordRow $r): bool => RecordRow::CONFLICT === $r->status));
        self::assertSame('attachment_in_use', $kept[0]->errors[0]['code'] ?? null);
        self::assertSame('Used by post ' . $other . '; it is kept', $kept[0]->errors[0]['message']);
    }

    public function test_a_download_without_time_left_waits_for_the_next_step(): void
    {
        $templateId = $this->saveTemplate('Thumbnail deferred', self::template());
        $csv = "sku,name,photo,alt\nTD1,Lamp 1," . $this->server?->url('/img/red.png') . ",\n"
            . 'TD2,Lamp 2,' . $this->server?->url('/img/blue.png') . ",\n";
        $dry = $this->dryRun($templateId, $this->upload($csv));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        $id = (int) $started->get_data()['id'];
        // Once a file was downloaded, the clock says the step's media deadline is near.
        $server = $this->server;
        $runner = self::runnerWithMedia(static fn (): float => microtime(true) + ($server?->hits() > 0 ? 1000.0 : 0.0));

        $first = $runner->step($id);

        self::assertTrue($first->more);
        $job = $runner->get($id);
        self::assertSame(['running', 1], [$job['status'] ?? null, $job['read'] ?? null], (string) wp_json_encode($job));
        self::assertCount(1, self::rows($id), 'the second record waits, unsaved');
        self::assertSame(1, $this->server?->hits());

        $done = $runner->runToEnd($id);
        self::assertSame(['completed', 2], [$done['status'], $done['counters']['created']], (string) wp_json_encode($done));
        self::assertSame(2, $this->server?->hits(), 'each file once');
        self::assertGreaterThan(0, (int) get_post_thumbnail_id(self::postFor('TD2')));
    }

    public function test_rollback_keeps_an_image_another_import_reused(): void
    {
        // Two feeds share a placeholder image (Ruling 39): the second reuses the first one's attachment.
        $posts = $this->saveTemplate('Placeholder posts', self::template());
        $first = $this->import($posts, $this->upload($this->csv('PA1', '/img/red.png')));
        $postA = self::postFor('PA1')->ID;
        $image = (int) get_post_thumbnail_id($postA);
        $products = $this->saveTemplate('Placeholder products', [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:image_id' => ['type' => 'image', 'from' => 'photo'],
            ],
        ]);
        $second = $this->import($products, $this->upload($this->csv('PB1', '/img/red.png')));
        self::assertSame(1, $second['counters']['created'], (string) wp_json_encode($second));
        $page = (int) get_posts(['post_type' => 'page', 'title' => 'Lamp PB1', 'fields' => 'ids'])[0];
        self::assertSame((string) $image, get_post_meta($page, 'image_id', true), 'the second feed reused it');
        self::assertSame(1, $this->server?->hits(), 'downloaded once');

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $done = self::runner()->runToEnd($rollback->start((int) $first['id']));

        self::assertSame('completed', $done['status'], (string) wp_json_encode($done));
        self::assertSame('trash', get_post_status($postA));
        self::assertInstanceOf(\WP_Post::class, get_post($image), 'the other import still uses it');
        $kept = array_values(array_filter(
            self::rows((int) $done['id']),
            static fn (RecordRow $r): bool => RecordRow::CONFLICT === $r->status,
        ));
        self::assertSame('attachment_in_use', $kept[0]->errors[0]['code'] ?? null);
        self::assertStringContainsString('import ' . $second['id'], $kept[0]->errors[0]['message']);
    }

    public function test_later_runs_keep_the_reuse_records_bounded(): void
    {
        $posts = $this->saveTemplate('Bounded posts', self::template());
        $this->import($posts, $this->upload($this->csv('BA1', '/img/red.png')));
        $image = (int) get_post_thumbnail_id(self::postFor('BA1'));
        // Five more runs of the same feed, as a schedule makes them: nothing changes, so nothing is written.
        for ($run = 0; $run < 5; $run++) {
            $job = $this->import($posts, $this->upload($this->csv('BA1', '/img/red.png')));
            self::assertSame(1, $job['counters']['unchanged'], (string) wp_json_encode($job));
        }
        self::assertSame([], get_post_meta($image, MediaImporter::META_USED_BY), 'runs that write nothing note nothing');

        // Another feed writes records that use it, five times.
        $pages = $this->saveTemplate('Bounded pages', self::pages());
        for ($run = 0; $run < 5; $run++) {
            $csv = "sku,name,photo,alt\nBB1,Lamp v" . $run . ',' . $this->server?->url('/img/red.png') . ",\n";
            $job = $this->import($pages, $this->upload($csv));
            self::assertSame(1, $job['counters'][0 === $run ? 'created' : 'updated'], (string) wp_json_encode($job));
        }

        self::assertCount(1, get_post_meta($image, MediaImporter::META_USED_BY), 'one row says another import uses it');
        self::assertSame(1, $this->server?->hits());
    }

    public function test_rollback_after_a_run_that_changed_nothing_still_deletes_the_image(): void
    {
        $templateId = $this->saveTemplate('Unchanged then rolled back', self::template());
        $first = $this->import($templateId, $this->upload($this->csv('RN1', '/img/red.png')));
        $image = (int) get_post_thumbnail_id(self::postFor('RN1'));
        $again = $this->import($templateId, $this->upload($this->csv('RN1', '/img/red.png')));
        self::assertSame(1, $again['counters']['unchanged'], (string) wp_json_encode($again));

        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $done = self::runner()->runToEnd($rollback->start((int) $first['id']));

        self::assertSame(['completed', 2], [$done['status'], $done['counters']['reverted']], (string) wp_json_encode($done));
        self::assertNull(get_post($image), 'the later run only looked it up');
    }

    public function test_a_filter_that_returns_no_list_keeps_what_uses_the_image(): void
    {
        $templateId = $this->saveTemplate('Broken veto', self::template());
        $job = $this->import($templateId, $this->upload($this->csv('BV1', '/img/red.png')));
        $image = (int) get_post_thumbnail_id(self::postFor('BV1'));
        $other = self::factoryPost('Another post');
        set_post_thumbnail($other, $image);
        $broken = static fn (): mixed => null;
        add_filter('flux_importer/attachment_in_use', $broken);
        try {
            $rollback = Plugin::getInstance()->container()->get(Rollback::class);
            $done = self::runner()->runToEnd($rollback->start((int) $job['id']));
        } finally {
            remove_filter('flux_importer/attachment_in_use', $broken);
        }

        self::assertSame('completed', $done['status'], (string) wp_json_encode($done));
        self::assertInstanceOf(\WP_Post::class, get_post($image), 'the post that shows it still counts');
    }

    /**
     * Pages whose `image_id` meta holds the image: another feed that can reuse the posts' images.
     *
     * @return array<string, mixed>
     */
    private static function pages(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'page'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:image_id' => ['type' => 'image', 'from' => 'photo'],
            ],
        ];
    }

    public function test_rollback_keeps_an_image_a_gallery_or_a_plugin_uses(): void
    {
        $templateId = $this->saveTemplate('Thumbnail galleries', self::template());
        $csv = "sku,name,photo,alt\nTG1,Lamp 1," . $this->server?->url('/img/red.png') . ",\n"
            . 'TG2,Lamp 2,' . $this->server?->url('/img/blue.png') . ",\n";
        $job = $this->import($templateId, $this->upload($csv));
        $red = (int) get_post_thumbnail_id(self::postFor('TG1'));
        $blue = (int) get_post_thumbnail_id(self::postFor('TG2'));
        $gallery = (int) wp_insert_post([
            'post_title' => 'A gallery',
            'post_status' => 'publish',
            'post_content' => '[gallery ids="1,' . $red . ',2"]',
        ]);
        $veto = static fn (array $users, int $id): array => $id === $blue ? [...$users, 'the gallery plugin'] : $users;
        add_filter('flux_importer/attachment_in_use', $veto, 10, 2);
        try {
            $rollback = Plugin::getInstance()->container()->get(Rollback::class);
            $done = self::runner()->runToEnd($rollback->start((int) $job['id']));
        } finally {
            remove_filter('flux_importer/attachment_in_use', $veto, 10);
        }

        self::assertSame('completed', $done['status'], (string) wp_json_encode($done));
        self::assertInstanceOf(\WP_Post::class, get_post($red), 'a gallery shortcode shows it');
        self::assertInstanceOf(\WP_Post::class, get_post($blue), 'a plugin said it uses it');
        $messages = [];
        foreach (self::rows((int) $done['id']) as $row) {
            if (RecordRow::CONFLICT === $row->status) {
                $messages[(int) $row->entityId] = $row->errors[0]['message'] ?? '';
            }
        }
        self::assertSame('Used by post ' . $gallery . '; it is kept', $messages[$red] ?? null);
        self::assertSame('Used by the gallery plugin; it is kept', $messages[$blue] ?? null);
    }

    public function test_update_fields_and_protect_edited_cover_the_featured_image(): void
    {
        $narrow = self::template();
        $narrow['rules'] = ['updateFields' => ['post_title']];
        $templateId = $this->saveTemplate('Thumbnail not updated', $narrow);
        $this->import($templateId, $this->upload($this->csv('TF1', '/img/red.png')));
        $red = (int) get_post_thumbnail_id(self::postFor('TF1'));

        $job = $this->import($templateId, $this->upload($this->csv('TF1', '/img/blue.png')));

        self::assertSame(1, $job['counters']['unchanged'], (string) wp_json_encode($job));
        self::assertSame($red, (int) get_post_thumbnail_id(self::postFor('TF1')), 'not in updateFields: kept');
        self::assertSame(0, $this->server?->hits('/img/blue.png'), 'and not downloaded');

        $guarded = self::template();
        $guarded['rules'] = ['protectEdited' => true];
        $protected = $this->saveTemplate('Thumbnail protected', $guarded);
        $this->import($protected, $this->upload($this->csv('TP1', '/img/red.png')));
        $post = self::postFor('TP1')->ID;
        // An editor picks another featured image.
        $chosen = self::factoryAttachment();
        set_post_thumbnail($post, $chosen);

        $job = $this->import($protected, $this->upload($this->csv('TP1', '/img/blue.png')));

        self::assertSame($chosen, (int) get_post_thumbnail_id($post), 'the editor\'s choice is kept');
        self::assertSame(0, $this->server?->hits('/img/blue.png'), (string) wp_json_encode($job));
    }

    public function test_an_editor_featured_image_goes_back_without_protect_edited(): void
    {
        $templateId = $this->saveTemplate('Thumbnail written over', self::template());
        $csv = $this->csv('TO1', '/img/red.png');
        $this->import($templateId, $this->upload($csv));
        $post = self::postFor('TO1')->ID;
        $red = (int) get_post_thumbnail_id($post);
        // An editor picks another featured image.
        set_post_thumbnail($post, self::factoryAttachment());

        $job = $this->import($templateId, $this->upload($csv));

        self::assertSame(1, $job['counters']['updated'], (string) wp_json_encode($job));
        self::assertSame($red, (int) get_post_thumbnail_id($post), 'the imported image is back');
        self::assertSame(1, $this->server?->hits('/img/red.png'), 'and reused, not downloaded again');
    }

    private static function factoryAttachment(): int
    {
        return (int) wp_insert_attachment(['post_title' => 'Chosen', 'post_mime_type' => 'image/png'], 'chosen.png');
    }

    /**
     * The container's runner with a media importer on `$clock`.
     *
     * @param \Closure(): float $clock
     */
    public static function runnerWithMedia(\Closure $clock): JobRunner
    {
        $base = self::runner();
        $class = new \ReflectionClass(JobRunner::class);
        $args = [];
        foreach (
            [
                'templates', 'jobs', 'records', 'planner', 'writer', 'engine', 'readers', 'validator', 'files',
                'sources', 'staged', 'lock', 'journal', 'revert',
            ] as $name
        ) {
            $args[] = $class->getProperty($name)->getValue($base);
        }
        $journal = Plugin::getInstance()->container()->get(Journal::class);

        return new JobRunner(...[...$args, null, new MediaImporter(new UrlGuard(true), new WpHttpTransport(), $journal, $clock)]);
    }

    private static function factoryPost(string $title): int
    {
        return (int) wp_insert_post(['post_title' => $title, 'post_status' => 'publish', 'post_type' => 'post']);
    }
}
