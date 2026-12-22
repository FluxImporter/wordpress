<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Attachment objects in `image` and `file` mappings on a real WordPress (template-format.md §12.2): the media map
 * knows an attachment by its `id` (meta `_flux_importer_media_key`), so a re-run whose URLs changed (Airtable's expire
 * and change on every fetch) reuses the attachment without a download and leaves the entry unchanged; the file is
 * named by `filename`; and a refused download says the link may have expired.
 */
final class AttachmentMediaTest extends TestCase
{
    use JobFixtures;

    private ?MediaServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/v1/att-red' => ['body' => MediaServer::png(200, 10, 10), 'headers' => ['Content-Type' => 'image/png']],
            '/v1/att-gone' => ['body' => 'gone', 'status' => 410],
            '/v1/manual' => ['body' => '%PDF-1.4 a manual', 'headers' => ['Content-Type' => 'application/pdf']],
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
     * @param  array<string, mixed> $photo
     * @return array<string, mixed>
     */
    private static function template(array $photo = []): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'jsonl'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_thumbnail' => $photo + ['type' => 'image', 'from' => 'Photos'],
            ],
        ];
    }

    /**
     * One record whose `Photos` is a list of attachments, as the Airtable connector writes it.
     *
     * @param list<array<string, mixed>> $photos
     */
    private static function jsonl(string $sku, array $photos): string
    {
        return (string) wp_json_encode(['sku' => $sku, 'name' => 'Chair ' . $sku, 'Photos' => $photos]) . "\n";
    }

    public function test_an_attachment_whose_url_changed_reuses_the_attachment_without_downloading(): void
    {
        $templateId = $this->saveTemplate('Attachment reused', self::template());
        $first = [['id' => 'attRed1', 'url' => (string) $this->server?->url('/v1/att-red') . '?sig=one', 'filename' => 'Red chair.png']];

        $job = $this->import($templateId, $this->upload(self::jsonl('AT1', $first), 'records.jsonl'));

        self::assertSame(['completed', 1], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        $thumbnail = (int) get_post_thumbnail_id(self::postFor('AT1'));
        self::assertGreaterThan(0, $thumbnail);
        self::assertSame(1, $this->server?->hits());
        self::assertSame(
            ['a' . hash('sha256', 'attRed1')],
            get_post_meta($thumbnail, MediaImporter::META_MEDIA_KEY),
            'the media key is in the attachment\'s meta',
        );
        self::assertSame('Red-chair.png', wp_basename((string) get_attached_file($thumbnail)), 'named by filename');

        $fingerprint = get_post_meta(self::postFor('AT1')->ID, Fingerprints::META_KEY, true);

        // A later fetch: the same attachment id, a new signed URL the old file isn't at.
        $requests = 0;
        $spy = static function ($pre) use (&$requests) {
            $requests++;
            return $pre;
        };
        $queries = [];
        $log = static function (string $sql) use (&$queries): string {
            if (str_contains($sql, MediaImporter::META_MEDIA_PREFIX)) {
                $queries[] = $sql;
            }
            return $sql;
        };
        add_filter('pre_http_request', $spy);
        add_filter('query', $log);
        try {
            $second = [['id' => 'attRed1', 'url' => 'https://dl.airtableusercontent.test/v2/new?sig=two']];
            $dry = $this->dryRun($templateId, $this->upload(self::jsonl('AT1', $second), 'records.jsonl'));
            $again = $this->import($templateId, $this->upload(self::jsonl('AT1', $second), 'records.jsonl'));
        } finally {
            remove_filter('pre_http_request', $spy);
            remove_filter('query', $log);
        }

        self::assertSame(0, $requests, 'nothing is requested');
        $byKey = "meta_key = '" . MediaImporter::META_MEDIA_PREFIX . 'a' . hash('sha256', 'attRed1') . "'";
        $lookups = array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'SELECT post_id'));
        self::assertNotSame([], $lookups, 'the lookup ran');
        foreach ($lookups as $sql) {
            self::assertStringContainsString($byKey, $sql, 'the lookup reads the meta_key index');
            self::assertStringNotContainsString('meta_value', $sql, 'the lookup never scans by meta_value');
        }
        self::assertSame(
            $fingerprint,
            get_post_meta(self::postFor('AT1')->ID, Fingerprints::META_KEY, true),
            'a changed attachment URL leaves the fingerprints as they were',
        );
        self::assertSame(1, $this->server?->hits());
        self::assertSame(1, $dry['counters']['unchanged'], (string) wp_json_encode($dry));
        self::assertSame(1, $again['counters']['unchanged'], (string) wp_json_encode($again));
        self::assertSame($thumbnail, (int) get_post_thumbnail_id(self::postFor('AT1')), 'the same attachment');
    }

    public function test_a_410_on_an_attachment_says_the_link_may_have_expired(): void
    {
        $templateId = $this->saveTemplate('Attachment expired', self::template());
        $photos = [['id' => 'attGone1', 'url' => (string) $this->server?->url('/v1/att-gone') . '?sig=old']];

        $job = $this->import($templateId, $this->upload(self::jsonl('AT2', $photos), 'records.jsonl'));

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(RecordRow::FAILED, $row->status);
        self::assertSame(
            [
                'field' => 'post_thumbnail',
                'code' => 'media_http_error',
                'message' => 'The server answered HTTP 410. The attachment link may have expired: fetch the source again.',
            ],
            $row->errors[0],
        );
    }

    public function test_a_url_refused_with_404_says_nothing_of_expiry(): void
    {
        $templateId = $this->saveTemplate('URL missing', self::template());
        $record = (string) wp_json_encode(['sku' => 'AT3', 'name' => 'Chair', 'Photos' => $this->server?->url('/v1/none')]);

        $job = $this->import($templateId, $this->upload($record . "\n", 'records.jsonl'));

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame('The server answered HTTP 404', self::rows((int) $job['id'])[0]->errors[0]['message'] ?? null);
    }

    public function test_refresh_downloads_an_attachment_again_once_per_job(): void
    {
        $templateId = $this->saveTemplate('Attachment refreshed', self::template(['refresh' => true]));
        $photos = [['id' => 'attRed2', 'url' => (string) $this->server?->url('/v1/att-red')]];
        $this->import($templateId, $this->upload(self::jsonl('AT4', $photos), 'records.jsonl'));
        $thumbnail = (int) get_post_thumbnail_id(self::postFor('AT4'));
        self::assertSame(1, $this->server?->hits());

        $job = $this->import($templateId, $this->upload(self::jsonl('AT4', $photos), 'records.jsonl'));

        self::assertSame(2, $this->server?->hits(), 'refresh downloads again');
        self::assertSame(1, $job['counters']['unchanged'], (string) wp_json_encode($job));
        self::assertSame($thumbnail, (int) get_post_thumbnail_id(self::postFor('AT4')), 'the same bytes, the same attachment');
    }

    public function test_a_file_mapping_takes_an_attachment_and_text_urls_keep_their_url_map(): void
    {
        $template = self::template();
        $template['fields']['meta:manual'] = ['type' => 'file', 'from' => 'Manual'];
        $templateId = $this->saveTemplate('Attachment file', $template);
        $record = [
            'sku' => 'AT5',
            'name' => 'Chair',
            'Photos' => $this->server?->url('/v1/att-red'),
            'Manual' => [['id' => 'attPdf', 'url' => $this->server?->url('/v1/manual') . '?sig=1', 'filename' => 'Manual.pdf', 'type' => 'application/pdf', 'size' => 17]],
        ];

        $job = $this->import($templateId, $this->upload((string) wp_json_encode($record) . "\n", 'records.jsonl'));

        self::assertSame(1, $job['counters']['created'], (string) wp_json_encode($job));
        $post = self::postFor('AT5');
        $manual = (int) get_post_meta($post->ID, 'manual', true);
        self::assertSame('application/pdf', get_post_mime_type($manual));
        self::assertSame(['a' . hash('sha256', 'attPdf')], get_post_meta($manual, MediaImporter::META_MEDIA_KEY));
        $photo = (int) get_post_thumbnail_id($post);
        self::assertSame([], get_post_meta($photo, MediaImporter::META_MEDIA_KEY), 'a text URL has no media key');
        self::assertSame(
            Fingerprints::fingerprint(['url' => MediaUrl::normalize((string) $this->server?->url('/v1/att-red')), 'alt' => null]),
            get_post_meta($post->ID, Fingerprints::META_KEY, true)['post_thumbnail'] ?? null,
            'a text URL is fingerprinted as before attachment objects, so an upgrade refreshes nothing',
        );
        self::assertNotSame('', get_post_meta($photo, MediaImporter::key(MediaUrl::normalize((string) $this->server?->url('/v1/att-red'))), true));
    }
}
