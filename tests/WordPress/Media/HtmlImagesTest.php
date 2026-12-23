<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\RecordRow;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Images inside `portableText` HTML (parity slice 9, spec I14, I15): each `<img>` is imported through the media
 * pipeline and its `src` rewritten to the attachment; relative addresses resolve against `baseUrl`; `imageErrors`
 * drops a failed image or fails the record.
 */
final class HtmlImagesTest extends TestCase
{
    use JobFixtures;

    private ?MediaServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/news/pics/sun.png' => ['body' => MediaServer::png(250, 200, 0), 'headers' => ['Content-Type' => 'image/png']],
            '/news/pics/lazy.png' => ['body' => MediaServer::png(0, 200, 250), 'headers' => ['Content-Type' => 'image/png']],
            '/news/pics/big.png' => ['body' => MediaServer::png(0, 250, 0), 'headers' => ['Content-Type' => 'image/png']],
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
     * @param  array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function template(array $options = []): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'csv'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'id'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'title'],
                'post_content' => $options + [
                    'type' => 'portableText',
                    'format' => 'html',
                    'from' => 'body',
                    'baseUrl' => $this->server?->url('/news/'),
                ],
            ],
        ];
    }

    private static function csv(string $key, string $html): string
    {
        return "id,title,body\n" . $key . ',Story ' . $key . ',"' . str_replace('"', '""', $html) . "\"\n";
    }

    public function test_img_src_imported_and_rewritten(): void
    {
        $templateId = $this->saveTemplate('Html images', $this->template());
        $html = '<p>Morning <img src="pics/sun.png" alt="The sun"> and again '
            . '<img src="' . $this->server?->url('/news/pics/sun.png') . '"></p><p><a href="more/today">More</a></p>';

        $job = $this->import($templateId, $this->upload(self::csv('H1', $html)));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $content = self::postFor('H1')->post_content;
        $ids = get_children(['post_parent' => self::postFor('H1')->ID, 'post_type' => 'attachment', 'fields' => 'ids']);
        self::assertCount(1, $ids, 'one attachment for the one URL, its parent the post');
        $id = (int) array_values($ids)[0];
        $url = (string) wp_get_attachment_url($id);
        self::assertSame(2, substr_count($content, 'src="' . $url . '"'), $content);
        self::assertStringContainsString('wp-image-' . $id, $content);
        self::assertStringContainsString('alt="The sun"', $content);
        self::assertStringNotContainsString('pics/sun.png', $content);
        self::assertStringContainsString('href="' . $this->server?->url('/news/more/today') . '"', $content);
        self::assertSame('The sun', get_post_meta($id, '_wp_attachment_image_alt', true));
        self::assertSame(1, $this->server?->hits('/news/pics/sun.png'));
    }

    public function test_post_content_keeps_no_data_flux_attribute_after_import(): void
    {
        $html = '<p>Desk <img src="pics/sun.png" alt="Sun" data-flux-attachment-id="notion:b:sun"'
            . ' data-flux-attachment-ref="block:sun" data-flux-attachment-expires="2099-01-01T00:00:00.000Z"></p>'
            . '<p>Gone <img src="pics/gone.png" data-flux-attachment-id="notion:b:gone"></p>';

        $imported = $this->saveTemplate('Html images attachment ids', $this->template());
        $job = $this->import($imported, $this->upload(self::csv('X1', $html)));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $content = self::postFor('X1')->post_content;
        self::assertStringNotContainsString('data-flux', $content);
        self::assertStringNotContainsString('gone.png', $content, 'the failed image is left out');
        $ids = MediaImporterTest::importedIds();
        self::assertCount(1, $ids);
        self::assertSame(['a' . hash('sha256', 'notion:b:sun')], get_post_meta($ids[0], MediaImporter::META_MEDIA_KEY));
        self::assertStringContainsString('wp-image-' . $ids[0], $content);

        $skipped = $this->saveTemplate('Html images skipped', $this->template(['images' => 'skip']));
        $job = $this->import($skipped, $this->upload(self::csv('X2', $html)));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $content = self::postFor('X2')->post_content;
        self::assertStringNotContainsString('data-flux', $content, 'skipped images are left out with their attributes');
        self::assertStringNotContainsString('<img', $content);
    }

    public function test_an_image_with_a_known_attachment_id_is_reused_whatever_its_url(): void
    {
        $templateId = $this->saveTemplate('Html images reuse', $this->template());
        $first = '<p><img src="pics/sun.png?sig=1" data-flux-attachment-id="notion:b:same"></p>';
        $this->import($templateId, $this->upload(self::csv('R1', $first)));
        self::assertSame(1, $this->server?->hits());

        $second = '<p><img src="https://expired.test/x.png?sig=2" data-flux-attachment-id="notion:b:same"'
            . ' data-flux-attachment-ref="block:same" data-flux-attachment-expires="2000-01-01T00:00:00Z"></p>';
        $job = $this->import($templateId, $this->upload(self::csv('R2', $second)));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        self::assertSame(1, $this->server?->hits(), 'nothing is downloaded');
        self::assertCount(1, MediaImporterTest::importedIds());
        self::assertStringContainsString('wp-image-' . MediaImporterTest::importedIds()[0], self::postFor('R2')->post_content);
    }

    public function test_image_errors_drop_or_fail(): void
    {
        $html = '<p>Sun <img src="pics/sun.png"> and moon <img src="pics/moon.png" alt="Moon"></p>';

        $dropTemplate = $this->saveTemplate('Html images drop', $this->template());
        $dropped = $this->import($dropTemplate, $this->upload(self::csv('D1', $html)));

        self::assertSame(1, $dropped['counters']['created'], (string) wp_json_encode($dropped));
        $content = self::postFor('D1')->post_content;
        self::assertStringNotContainsString('moon.png', $content, 'the failed image is left out');
        self::assertSame(1, substr_count($content, '<img'), $content);
        $row = self::rows((int) $dropped['id'])[0];
        $codes = array_column($row->warnings, 'code');
        self::assertContains('image_dropped', $codes, (string) wp_json_encode($row->warnings));
        $warning = $row->warnings[(int) array_search('image_dropped', $codes, true)];
        self::assertStringStartsWith('media_http_error: ' . $this->server?->url('/news/pics/moon.png'), $warning['message']);

        $failTemplate = $this->saveTemplate('Html images fail', $this->template(['imageErrors' => 'fail']));
        $failed = $this->import($failTemplate, $this->upload(self::csv('F1', $html)));

        self::assertSame(1, $failed['counters']['failed'], (string) wp_json_encode($failed));
        $row = self::rows((int) $failed['id'])[0];
        self::assertSame(RecordRow::FAILED, $row->status);
        self::assertSame('media_http_error', $row->errors[0]['code'] ?? null, (string) wp_json_encode($row->errors));
        self::assertSame([], self::postsFor('F1'), 'nothing is written');
    }

    public function test_lazy_and_srcset_images_are_imported_from_their_real_source(): void
    {
        $templateId = $this->saveTemplate('Html images lazy', $this->template());
        $html = '<p><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" data-src="pics/lazy.png" alt="Lazy">'
            . '<img srcset="pics/sun.png 480w, pics/big.png 960w" sizes="100vw" alt="Wide"></p>';

        $job = $this->import($templateId, $this->upload(self::csv('L1', $html)));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame([], $row->warnings, 'nothing removed, nothing dropped');
        $content = self::postFor('L1')->post_content;
        self::assertSame(2, substr_count($content, 'wp-image-'), $content);
        self::assertStringNotContainsString('data:', $content);
        self::assertStringNotContainsString('srcset', $content);
        self::assertSame([1, 1, 0], [
            $this->server?->hits('/news/pics/lazy.png'),
            $this->server?->hits('/news/pics/big.png'),
            $this->server?->hits('/news/pics/sun.png'),
        ], 'the lazy source, and the widest srcset candidate');
    }

    public function test_fail_mode_stops_at_the_first_failed_image(): void
    {
        $templateId = $this->saveTemplate('Html images first fail', $this->template(['imageErrors' => 'fail']));
        $html = '<p><img src="pics/gone.png"><img src="pics/sun.png"><img src="pics/lazy.png"></p>';

        $job = $this->import($templateId, $this->upload(self::csv('FF1', $html)));

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame(1, $this->server?->hits(), 'nothing is downloaded after the record failed');
        self::assertSame([], MediaImporterTest::importedIds(), 'and nothing is stored');
    }

    public function test_dead_images_that_defer_the_record_are_not_fetched_again(): void
    {
        $templateId = $this->saveTemplate('Html images dead', $this->template());
        $html = '<p><img src="pics/d1.png"><img src="pics/d2.png"><img src="pics/d3.png"><img src="pics/d4.png"></p>';
        $dry = $this->dryRun($templateId, $this->upload(self::csv('DD1', $html)));
        $id = (int) $this->call('POST', '/jobs/' . $dry['id'] . '/start')->get_data()['id'];
        // Each failed download takes most of a step's window, as a dead host's timeout would.
        $server = $this->server;
        $runner = ThumbnailTest::runnerWithMedia(static fn (): float => microtime(true) + 15.0 * (int) $server?->hits());

        $steps = 0;
        do {
            $progress = $runner->step($id, 1.0);
            ++$steps;
        } while ($progress->more && $steps < 8);

        $job = $runner->get($id);
        self::assertSame(['completed', 1], [$job['status'] ?? null, $job['counters']['created'] ?? null], (string) wp_json_encode($job));
        self::assertGreaterThan(1, $steps, 'the record was deferred');
        self::assertSame(4, $this->server?->hits(), 'each dead image is fetched once');
        $row = self::rows($id)[0];
        self::assertCount(4, array_filter($row->warnings, static fn (array $w): bool => 'image_dropped' === $w['code']));
    }
}
