<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\RecordRow;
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
}
