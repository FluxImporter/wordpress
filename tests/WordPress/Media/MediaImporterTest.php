<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\Journal;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Url\CurlTransport;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The media pipeline on a real WordPress (parity slice 9, spec I5-I11): the URL map and the SHA-256 dedupe, refresh,
 * the allowlist, the URL guard and the upload limit, each through a local web server.
 */
final class MediaImporterTest extends TestCase
{
    private ?MediaServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        try {
            self::deleteImported();
            $this->server?->stop();
            $this->server = null;
        } finally {
            // Always, so a failure above never leaves the test's transaction open.
            parent::tearDown();
        }
    }

    /**
     * Deletes the attachments (and their files) the importer stored during the test, before its transaction is rolled
     * back: the files would stay otherwise.
     */
    public static function deleteImported(): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
            MediaImporter::META_SHA256,
        ));
        foreach ($ids as $id) {
            wp_delete_attachment((int) $id, true);
        }
    }

    private static function importer(bool $allowPrivate = true): MediaImporter
    {
        global $wpdb;

        return new MediaImporter(new UrlGuard($allowPrivate), new CurlTransport(), new Journal($wpdb));
    }

    private static function session(MediaImporter $importer, int $jobId = 0, ?int $maxBytes = null): MediaImporter
    {
        return $importer->session($jobId, false, 1, $maxBytes ?? (int) wp_max_upload_size(), microtime(true) + 60);
    }

    public function test_dedupes_by_hash_across_urls(): void
    {
        $red = MediaServer::png(255, 0, 0);
        $this->server = MediaServer::start([
            '/a/red.png' => ['body' => $red, 'headers' => ['Content-Type' => 'image/png']],
            '/b/same.png' => ['body' => $red, 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $media = self::session(self::importer());

        $first = $media->fromUrl($this->server->url('/a/red.png'), 'A red dot', false, 0);
        $second = $media->fromUrl($this->server->url('/b/same.png'), null, false, 0);

        self::assertNull($first->warning, (string) wp_json_encode($first->warning));
        self::assertNotNull($first->attachmentId);
        self::assertSame($first->attachmentId, $second->attachmentId, 'the same bytes reuse the attachment');
        self::assertSame(hash('sha256', $red), get_post_meta((int) $first->attachmentId, MediaImporter::META_SHA256, true));
        self::assertSame('A red dot', get_post_meta((int) $first->attachmentId, '_wp_attachment_image_alt', true));
        self::assertSame(wp_get_attachment_url((int) $first->attachmentId), $first->url);
        self::assertSame('image/png', get_post_mime_type((int) $first->attachmentId));

        $again = $media->fromUrl($this->server->url('/a/red.png'), null, false, 0);
        self::assertSame($first->attachmentId, $again->attachmentId);
        self::assertSame(1, $this->server->hits('/a/red.png'), 'a URL the map has is not downloaded again');
        self::assertSame($first->attachmentId, self::importer()->lookup($this->server->url('/b/same.png'))->attachmentId);
    }

    public function test_refresh_downloads_again(): void
    {
        $this->server = MediaServer::start([
            '/c.png' => ['body' => MediaServer::png(0, 0, 255), 'headers' => ['Content-Type' => 'image/png'], 'etag' => '"v1"'],
        ]);
        $url = $this->server->url('/c.png');
        $first = self::session(self::importer(), 1)->fromUrl($url, null, false, 0);
        self::assertNotNull($first->attachmentId, (string) wp_json_encode($first->warning));

        $kept = self::session(self::importer(), 2)->fromUrl($url, null, false, 0);
        self::assertSame([$first->attachmentId, 1], [$kept->attachmentId, $this->server->hits('/c.png')]);

        $unchanged = self::session(self::importer(), 3)->fromUrl($url, null, true, 0);
        self::assertSame($first->attachmentId, $unchanged->attachmentId, 'a 304 keeps the attachment');
        self::assertSame(2, $this->server->hits('/c.png'), 'refresh asks the server again');

        $this->server->routes([
            '/c.png' => ['body' => MediaServer::png(0, 255, 0), 'headers' => ['Content-Type' => 'image/png'], 'etag' => '"v2"'],
        ]);
        $session = self::session(self::importer(), 4);
        $changed = $session->fromUrl($url, null, true, 0);
        self::assertNotNull($changed->attachmentId);
        self::assertNotSame($first->attachmentId, $changed->attachmentId, 'changed bytes are a new attachment');
        self::assertInstanceOf(\WP_Post::class, get_post((int) $first->attachmentId), 'the old one stays');
        self::assertSame($changed->attachmentId, self::importer()->lookup($url)->attachmentId);

        $session->fromUrl($url, null, true, 0);
        self::assertSame(3, $this->server->hits('/c.png'), 'a file is refreshed at most once per job');
    }

    public function test_refuses_type_outside_allowlist(): void
    {
        $this->server = MediaServer::start([
            '/logo.svg' => [
                'body' => '<svg xmlns="http://www.w3.org/2000/svg"><circle r="1"/></svg>',
                'headers' => ['Content-Type' => 'image/svg+xml'],
            ],
            '/fake.png' => ['body' => '<html><body>no</body></html>', 'headers' => ['Content-Type' => 'image/png']],
            '/manual.pdf' => ['body' => "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'headers' => ['Content-Type' => 'application/pdf']],
        ]);
        $media = self::session(self::importer());

        foreach (['/logo.svg', '/fake.png'] as $path) {
            $result = $media->fromUrl($this->server->url($path), null, false, 0);
            self::assertNull($result->attachmentId, $path);
            self::assertSame('media_type_not_allowed', $result->warning['code'] ?? null, $path);
        }
        $pdf = $media->fromUrl($this->server->url('/manual.pdf'), null, false, 0);
        self::assertSame('media_type_not_allowed', $pdf->warning['code'] ?? null, 'an image mapping takes images only');
        self::assertStringContainsString('application/pdf', (string) ($pdf->warning['message'] ?? ''));

        $file = $media->fromUrl($this->server->url('/manual.pdf'), null, false, 0, 'file');
        self::assertNull($file->warning, (string) wp_json_encode($file->warning));
        self::assertSame('application/pdf', get_post_mime_type((int) $file->attachmentId));
    }

    public function test_refuses_private_host_in_production(): void
    {
        $this->server = MediaServer::start([
            '/d.png' => ['body' => MediaServer::png(1, 2, 3), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $url = $this->server->url('/d.png');
        $production = self::importer(false);

        $looked = $production->lookup($url);
        $fetched = self::session($production)->fromUrl($url, null, false, 0);

        self::assertSame('media_blocked', $looked->warning['code'] ?? null);
        self::assertSame('media_blocked', $fetched->warning['code'] ?? null);
        self::assertNull($fetched->attachmentId);
        self::assertSame(0, $this->server->hits(), 'nothing is requested');
    }

    public function test_too_large_refused(): void
    {
        $big = MediaServer::png(9, 9, 9) . str_repeat("\0", 400);
        $this->server = MediaServer::start([
            '/big.png' => ['body' => $big, 'headers' => ['Content-Type' => 'image/png']],
        ]);

        $result = self::session(self::importer(), 0, 300)->fromUrl($this->server->url('/big.png'), null, false, 0);

        self::assertNull($result->attachmentId);
        self::assertSame('media_too_large', $result->warning['code'] ?? null);
        self::assertSame('The file is larger than the limit of 300 bytes', $result->warning['message'] ?? null);
    }
}
