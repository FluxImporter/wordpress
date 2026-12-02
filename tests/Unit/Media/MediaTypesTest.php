<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\MediaTypes;
use PHPUnit\Framework\TestCase;

/**
 * What a downloaded file is and whether the site takes it (parity slice 9, spec I9; EmDash's `sniffMime`,
 * `mediaTypeOf`, `mediaFilename`).
 */
final class MediaTypesTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    private function file(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'flux-type-');
        file_put_contents($path, $bytes);
        $this->paths[] = $path;

        return $path;
    }

    public function test_sniff_reads_the_magic_bytes(): void
    {
        self::assertSame('image/png', MediaTypes::sniff("\x89PNG\r\n\x1a\nrest"));
        self::assertSame('image/jpeg', MediaTypes::sniff("\xff\xd8\xff\xe0"));
        self::assertSame('image/gif', MediaTypes::sniff('GIF89a....'));
        self::assertSame('image/webp', MediaTypes::sniff('RIFF....WEBPVP8 '));
        self::assertSame('audio/wav', MediaTypes::sniff('RIFF....WAVEfmt '));
        self::assertSame('application/pdf', MediaTypes::sniff('%PDF-1.7'));
        self::assertSame('video/mp4', MediaTypes::sniff("\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00"));
        self::assertSame('image/avif', MediaTypes::sniff("\x00\x00\x00\x1cftypmif1\x00\x00\x00\x00mif1avif"));
        self::assertSame('audio/mpeg', MediaTypes::sniff('ID3....'));
        self::assertNull(MediaTypes::sniff('plain text'));
    }

    public function test_markup_is_never_a_media_type(): void
    {
        $svg = $this->file("\xef\xbb\xbf  \n<svg xmlns=\"http://www.w3.org/2000/svg\"/>");
        $blank = $this->file("   \n\t");

        self::assertTrue(MediaTypes::looksLikeMarkup($svg));
        self::assertTrue(MediaTypes::looksLikeMarkup($blank));
        self::assertFalse(MediaTypes::looksLikeMarkup($this->file("\x89PNG\r\n\x1a\n")));
        self::assertSame(
            ['ok' => false, 'message' => 'The file is markup (HTML, SVG or XML), which is never imported'],
            MediaTypes::of($svg, 'image/svg+xml', 'https://x.test/a.svg'),
        );
    }

    public function test_the_bytes_decide_the_type(): void
    {
        $png = $this->file("\x89PNG\r\n\x1a\n....");
        $unknown = $this->file('opaque bytes');

        self::assertSame(['ok' => true, 'mime' => 'image/png'], MediaTypes::of($png, 'image/jpeg', 'https://x/a.jpg'));
        self::assertSame(['ok' => true, 'mime' => 'video/webm'], MediaTypes::of($unknown, 'video/webm', 'https://x/v'));
        self::assertFalse(MediaTypes::of($unknown, 'image/png', 'https://x/a.png')['ok']);
        self::assertSame(['ok' => true, 'mime' => 'audio/mpeg'], MediaTypes::of($unknown, null, 'https://x/s.MP3'));
        self::assertFalse(MediaTypes::of($unknown, 'application/octet-stream', 'https://x/a.bin')['ok']);
        self::assertFalse(MediaTypes::of($unknown, 'text/plain', 'https://x/a.txt')['ok']);
    }

    public function test_problem_is_the_allowlist_and_the_sites_types(): void
    {
        $wp = ['image/png', 'image/jpeg', 'application/pdf', 'video/mp4', 'audio/mpeg'];

        self::assertNull(MediaTypes::problem('image/png', 'image', $wp));
        self::assertNull(MediaTypes::problem('application/pdf', 'file', $wp));
        self::assertSame('An image mapping can\'t take application/pdf', MediaTypes::problem('application/pdf', 'image', $wp));
        self::assertSame('The site does not accept image/jxl uploads', MediaTypes::problem('image/jxl', 'image', $wp));
        self::assertSame('The site does not accept text/html uploads', MediaTypes::problem('text/html', 'file', $wp));
        self::assertSame('The site does not accept image/heic uploads', MediaTypes::problem('image/heic', 'file', ['image/heic']));
    }

    public function test_filename_is_safe_with_the_types_extension(): void
    {
        self::assertSame('red-lamp.jpg', MediaTypes::filename('https://x.test/p/red%20lamp.jpeg?x=1', 'image/jpeg'));
        self::assertSame('media.png', MediaTypes::filename('https://x.test/', 'image/png'));
        self::assertSame('photo.bin', MediaTypes::filename('https://x.test/photo.heic', 'image/heic'));
        $long = MediaTypes::filename('https://x.test/' . str_repeat('a', 300) . '.png', 'image/png');
        self::assertSame(MediaTypes::MAX_FILENAME_LENGTH, strlen($long));
    }
}
