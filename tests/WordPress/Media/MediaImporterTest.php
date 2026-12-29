<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\Journal;
use FluxImporter\Media\DownloadAuthoriser;
use FluxImporter\Media\MediaDeferred;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\SuppliesDownloadHeaders;
use FluxImporter\Sources\Url\WpHttpTransport;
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

        return new MediaImporter(new UrlGuard($allowPrivate), new WpHttpTransport(), new Journal($wpdb));
    }

    private static function session(MediaImporter $importer, int $jobId = 0, ?int $maxBytes = null): MediaImporter
    {
        return $importer->session($jobId, false, 1, $maxBytes ?? (int) wp_max_upload_size(), microtime(true) + 60);
    }

    public function test_the_steady_deadline_defers_a_download_the_wall_clock_would_let_start(): void
    {
        global $wpdb;
        $this->server = MediaServer::start([
            '/red.png' => ['body' => MediaServer::png(255, 0, 0), 'headers' => ['Content-Type' => 'image/png']],
            '/blue.png' => ['body' => MediaServer::png(0, 0, 255), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $steady = 100.0;
        $importer = new MediaImporter(
            new UrlGuard(true),
            new WpHttpTransport(),
            new Journal($wpdb),
            null,
            static function () use (&$steady): float {
                return $steady;
            },
        );
        // The wall clock, stepped back, still has a minute; the steady clock, 25 s.
        $media = $importer->session(0, false, 1, (int) wp_max_upload_size(), microtime(true) + 60, false, $steady + 25.0);
        self::assertNotNull($media->fromUrl($this->server->url('/red.png'), null, false, 0)->attachmentId);

        $steady += 22.0;
        try {
            $media->fromUrl($this->server->url('/blue.png'), null, false, 0);
            self::fail('3 s left on the steady clock is too little to start another download');
        } catch (MediaDeferred) {
            self::assertSame(1, $this->server->hits(), 'the second file waits for the next step');
        }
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
        self::assertSame(
            '1',
            get_post_meta((int) $first->attachmentId, MediaImporter::META_SHA256 . '_' . hash('sha256', $red), true),
            'the hash is in a meta key too, so the dedupe is one index probe',
        );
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
        // A network can narrow the types its sites accept (`upload_filetypes`; wp-env's network takes images only).
        $network = static fn (mixed $types): mixed => is_string($types) ? $types . ' pdf' : $types;
        add_filter('site_option_upload_filetypes', $network);
        $pdf = $media->fromUrl($this->server->url('/manual.pdf'), null, false, 0);
        self::assertSame('media_type_not_allowed', $pdf->warning['code'] ?? null, 'an image mapping takes images only');
        self::assertStringContainsString('application/pdf', (string) ($pdf->warning['message'] ?? ''));

        $file = $media->fromUrl($this->server->url('/manual.pdf'), null, false, 0, 'file');
        remove_filter('site_option_upload_filetypes', $network);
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

    public function test_too_large_refused_while_streaming(): void
    {
        $big = MediaServer::png(9, 9, 9) . str_repeat("\0", 400);
        $this->server = MediaServer::start([
            '/big.png' => ['body' => $big, 'headers' => ['Content-Type' => 'image/png'], 'chunked' => true],
        ]);
        $before = self::tempFiles();

        $result = self::session(self::importer(), 0, 300)->fromUrl($this->server->url('/big.png'), null, false, 0);

        self::assertSame('media_too_large', $result->warning['code'] ?? null, (string) wp_json_encode($result->warning));
        self::assertSame([], array_diff(self::tempFiles(), $before), 'the cut download leaves no temporary file');
    }

    public function test_a_redirect_to_a_blocked_address_is_refused(): void
    {
        $this->server = MediaServer::start([
            '/hop.png' => ['body' => '', 'status' => 302, 'headers' => ['Location' => 'ftp://127.0.0.1/x.png']],
        ]);

        $result = self::session(self::importer())->fromUrl($this->server->url('/hop.png'), null, false, 0);

        self::assertNull($result->attachmentId);
        self::assertSame('media_blocked', $result->warning['code'] ?? null);
        self::assertSame(1, $this->server->hits());
    }

    public function test_failed_downloads_leave_no_temporary_files_and_old_ones_are_swept(): void
    {
        $this->server = MediaServer::start([
            '/text.png' => ['body' => 'plain text', 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $stale = get_temp_dir() . 'flux-media-stale-test.upload';
        file_put_contents($stale, 'left by a crash');
        touch($stale, time() - 7200);
        $fresh = get_temp_dir() . 'flux-media-fresh-test';
        file_put_contents($fresh, 'another step\'s download');
        $before = self::tempFiles();

        try {
            $media = self::session(self::importer());
            $missing = $media->fromUrl($this->server->url('/none.png'), null, false, 0);
            $refused = $media->fromUrl($this->server->url('/text.png'), null, false, 0);

            self::assertSame(['media_http_error', 'media_type_not_allowed'], [$missing->warning['code'] ?? null, $refused->warning['code'] ?? null]);
            self::assertFileDoesNotExist($stale, 'a session sweeps temporary files older than an hour');
            self::assertFileExists($fresh, 'a recent one may be another step\'s');
            self::assertSame([], array_diff(self::tempFiles(), $before));
        } finally {
            @unlink($stale);
            @unlink($fresh);
        }
    }

    public function test_a_crash_while_making_sizes_leaves_one_tracked_attachment(): void
    {
        global $wpdb;
        $this->server = MediaServer::start([
            '/huge.png' => ['body' => MediaServer::png(1, 2, 3), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $url = $this->server->url('/huge.png');
        // As a fatal error in the image editor would: every time.
        $crash = static function (): never {
            throw new \RuntimeException('Allowed memory size exhausted');
        };
        add_filter('wp_generate_attachment_metadata', $crash);
        try {
            $media = self::importer()->session(77, true, 1, (int) wp_max_upload_size(), microtime(true) + 60);
            try {
                $media->fromUrl($url, null, false, 0);
                self::fail('the crash should have stopped the download');
            } catch (\RuntimeException $e) {
                self::assertSame('Allowed memory size exhausted', $e->getMessage());
            }
            $stored = self::importedIds();
            self::assertCount(1, $stored, 'the attachment exists');
            $id = $stored[0];
            self::assertNotNull((new Journal($wpdb))->forObject(77, Journal::ATTACHMENT, $id), 'journalled before sizes');
            self::assertSame($id, self::importer()->lookup($url)->attachmentId, 'mapped before sizes');

            // The next step: the URL is the attachment, and the sizes that crashed are not tried again.
            $again = self::importer()->session(77, true, 1, (int) wp_max_upload_size(), microtime(true) + 60)
                ->fromUrl($url, null, false, 0);
        } finally {
            remove_filter('wp_generate_attachment_metadata', $crash);
        }

        self::assertSame($id, $again->attachmentId, (string) wp_json_encode($again->warning));
        self::assertSame([$id], self::importedIds(), 'no second copy');
        self::assertSame(1, $this->server->hits());
        self::assertSame('', get_post_meta($id, MediaImporter::META_SIZES, true), 'the marker is gone');
        $meta = wp_get_attachment_metadata($id);
        self::assertSame([1, 1], [$meta['width'] ?? null, $meta['height'] ?? null], 'it has its dimensions');
    }

    public function test_sizes_cut_short_once_are_made_on_the_next_use(): void
    {
        $this->server = MediaServer::start([
            '/wide.png' => ['body' => self::picture(400, 300), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $url = $this->server->url('/wide.png');
        // The step is killed while WordPress makes the sizes, once.
        $crashes = 1;
        $crash = static function (array $sizes) use (&$crashes): array {
            if ($crashes-- > 0) {
                throw new \RuntimeException('Maximum execution time exceeded');
            }
            return $sizes;
        };
        add_filter('intermediate_image_sizes_advanced', $crash);
        add_filter('wp_get_missing_image_subsizes', $crash);
        try {
            $killed = self::crashed(static fn () => self::sizesSession()->fromUrl($url, null, false, 0));
            self::assertSame('Maximum execution time exceeded', $killed, 'the step is killed');
            $again = self::sizesSession()->fromUrl($url, null, false, 0);
        } finally {
            remove_filter('intermediate_image_sizes_advanced', $crash);
            remove_filter('wp_get_missing_image_subsizes', $crash);
        }

        self::assertNotNull($again->attachmentId, (string) wp_json_encode($again->warning));
        self::assertNull($again->notice);
        $meta = wp_get_attachment_metadata($again->attachmentId);
        self::assertArrayHasKey('thumbnail', $meta['sizes'] ?? [], 'the sizes are made on the second try');
        self::assertSame('', get_post_meta($again->attachmentId, MediaImporter::META_SIZES, true));
    }

    public function test_sizes_that_crash_twice_are_skipped_with_a_warning_and_keep_what_wordpress_saved(): void
    {
        $this->server = MediaServer::start([
            '/wide.png' => ['body' => self::picture(400, 300), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        $url = $this->server->url('/wide.png');
        $crash = static function (): never {
            throw new \RuntimeException('Allowed memory size exhausted');
        };
        add_filter('intermediate_image_sizes_advanced', $crash);
        add_filter('wp_get_missing_image_subsizes', $crash);
        try {
            foreach ([1, 2] as $attempt) {
                $crashed = self::crashed(static fn () => self::sizesSession()->fromUrl($url, null, false, 0));
                self::assertSame('Allowed memory size exhausted', $crashed, 'attempt ' . $attempt);
            }
            $third = self::sizesSession()->fromUrl($url, null, false, 0);
        } finally {
            remove_filter('intermediate_image_sizes_advanced', $crash);
            remove_filter('wp_get_missing_image_subsizes', $crash);
        }

        $id = (int) $third->attachmentId;
        self::assertSame([$id], self::importedIds(), 'one attachment');
        self::assertSame(1, $this->server->hits());
        self::assertSame('media_sizes_skipped', $third->notice['code'] ?? null);
        self::assertStringStartsWith($url . ': ', $third->notice['message'] ?? '');
        self::assertSame('', get_post_meta($id, MediaImporter::META_SIZES, true), 'not tried again');
        $meta = wp_get_attachment_metadata($id);
        self::assertSame([400, 300], [$meta['width'] ?? null, $meta['height'] ?? null]);
        self::assertArrayHasKey('image_meta', $meta, 'what WordPress saved before the crash is kept');
    }

    public function test_a_photo_keeps_its_embedded_title_and_caption(): void
    {
        $this->server = MediaServer::start([
            '/harbour.jpg' => ['body' => self::photo('Harbour at dawn', 'Boats leaving at first light'), 'headers' => [
                'Content-Type' => 'image/jpeg',
            ]],
            '/plain.png' => ['body' => MediaServer::png(1, 2, 3), 'headers' => ['Content-Type' => 'image/png']],
        ]);

        $photo = (int) self::session(self::importer())->fromUrl($this->server->url('/harbour.jpg'), null, false, 0)
            ->attachmentId;
        $plain = (int) self::session(self::importer())->fromUrl($this->server->url('/plain.png'), null, false, 0)
            ->attachmentId;

        self::assertSame('Harbour at dawn', get_post($photo)?->post_title);
        self::assertSame('Boats leaving at first light', get_post($photo)?->post_content);
        self::assertSame('plain', get_post($plain)?->post_title, 'without one, the file\'s name');
    }

    /**
     * What the step crashed with, or null.
     */
    private static function crashed(\Closure $step): ?string
    {
        try {
            $step();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private static function sizesSession(): MediaImporter
    {
        return self::importer()->session(78, true, 1, (int) wp_max_upload_size(), microtime(true) + 60);
    }

    /**
     * A PNG of `$width` by `$height`, large enough for WordPress's image sizes.
     */
    private static function picture(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 120, 200));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * A JPEG whose IPTC data holds a title and a caption, as a camera or a photo library writes them.
     */
    private static function photo(string $title, string $caption): string
    {
        // wp_tempnam() lives in wp-admin/includes/file.php, which only some tests load before this one.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $image = imagecreatetruecolor(20, 20);
        $file = (string) wp_tempnam('flux-photo');
        imagejpeg($image, $file);
        $tag = static fn (int $number, string $value): string => "\x1C\x02" . chr($number) . pack('n', strlen($value))
            . $value;
        $jpeg = (string) iptcembed($tag(5, $title) . $tag(120, $caption), $file);
        wp_delete_file($file);

        return $jpeg;
    }

    /**
     * The attachments the importer stored, oldest first.
     *
     * @return list<int>
     */
    public static function importedIds(): array
    {
        global $wpdb;

        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id",
            MediaImporter::META_SHA256,
        )));
    }

    /**
     * The importer's temporary files.
     *
     * @return list<string>
     */
    private static function tempFiles(): array
    {
        return array_values(array_filter(glob(get_temp_dir() . 'flux-media-*') ?: [], 'is_file'));
    }

    public function test_a_401_from_another_origins_hop_is_not_re_asked_and_the_header_never_reaches_it(): void
    {
        // Two servers are two origins: the first redirects to the second, which refuses.
        $cdn = MediaServer::start(['/signed/1.png' => ['body' => '', 'status' => 401, 'authorization' => 'Bearer never-sent']]);
        $this->server = MediaServer::start([
            '/media/1' => ['body' => '', 'status' => 302, 'headers' => ['Location' => $cdn->url('/signed/1.png')], 'authorization' => 'Bearer test-download-token-1'],
            '/media/2.png' => ['body' => MediaServer::png(1, 2, 3), 'headers' => ['Content-Type' => 'image/png'], 'authorization' => 'Bearer test-download-token-1'],
        ]);
        try {
            $calls = [];
            $session = self::session(self::importer());
            $session->authoriseWith(self::authoriser($calls, ['Bearer test-download-token-1', 'Bearer test-download-token-2']));

            $first = $session->fromUrl($this->server->url('/media/1'), null, false, 0, 'image', 'a1', null, null, null, true);
            $second = $session->fromUrl($this->server->url('/media/2.png'), null, false, 0, 'image', 'a2', null, null, null, true);

            self::assertSame('media_http_error', $first->warning['code'] ?? null);
            self::assertSame('The server answered HTTP 401. ' . MediaImporter::CREDENTIALS_HINT, $first->warning['message'] ?? null);
            self::assertGreaterThan(0, (int) $second->attachmentId, 'the origin is not refused: the cached header still works');
            self::assertSame([[ 'http://127.0.0.1:' . $this->server->port, false]], $calls, 'one call, no re-ask');
            self::assertSame([null], $cdn->authorizations('/signed/1.png'), 'the other origin never got the header');
            self::assertSame(['Bearer test-download-token-1'], $this->server->authorizations('/media/1'));
        } finally {
            $cdn->stop();
        }
    }

    public function test_a_waiting_or_too_late_token_defers_the_record_and_keeps_nothing_of_the_error(): void
    {
        $this->server = MediaServer::start([
            '/media/1.png' => ['body' => MediaServer::png(4, 5, 6), 'headers' => ['Content-Type' => 'image/png']],
        ]);
        foreach ([
            new ProviderError('CONNECT_FAILED', 'token lock held for test-download-token-9', 503, null, null, null, microtime(true) + 2),
            new ProviderError('CONNECT_FAILED', 'too late for test-download-token-9', tooLate: true),
        ] as $error) {
            $calls = [];
            $session = self::session(self::importer());
            $session->authoriseWith(self::authoriser($calls, [$error, 'Bearer test-download-token-1']));
            try {
                // The step's first download is deferred too: the next step asks again.
                $session->fromUrl($this->server->url('/media/1.png'), null, false, 0, 'image', 'a1', null, null, null, true);
                self::fail('The record should have been deferred');
            } catch (MediaDeferred $e) {
                self::assertStringNotContainsString('test-download-token', $e->getMessage() . wp_json_encode($e->failed));
            }
            self::assertSame(0, $this->server->hits(), 'nothing downloaded');
            self::assertCount(1, $calls);
        }
    }

    /**
     * An authoriser over a provider answering `$answers` in order (a `Throwable` is thrown), recording each call's
     * origin and `fresh`.
     *
     * @param list<array{string, bool}> $calls
     * @param list<string|\Throwable>   $answers
     */
    private static function authoriser(array &$calls, array $answers): DownloadAuthoriser
    {
        $provider = new class ($calls, $answers) implements SourceProviderInterface, SuppliesDownloadHeaders {
            /**
             * @param list<array{string, bool}> $calls
             * @param list<string|\Throwable>   $answers
             */
            public function __construct(private array &$calls, private array $answers)
            {
            }

            public function kind(): string
            {
                return 'test-headers';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new \RuntimeException('not fetched here');
            }

            public function downloadHeaders(array $config, array $secrets, array $tokens, string $origin, bool $fresh = false): ?array
            {
                $this->calls[] = [$origin, $fresh];
                $answer = array_shift($this->answers);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return null === $answer ? null : ['authorization' => $answer];
            }
        };
        $now = microtime(true);

        return DownloadAuthoriser::forJob($provider, [], [], static fn (float $deadline): array => [], static fn (): float => microtime(true), $now + 60, $now + 60);
    }
}
