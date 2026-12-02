<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\MediaError;
use FluxImporter\Media\MediaUrl;
use PHPUnit\Framework\TestCase;

/**
 * The URL map's form of a URL and relative addresses (parity slice 9, spec I4, I14, I15).
 */
final class MediaUrlTest extends TestCase
{
    public function test_normalize_gives_one_form_for_the_same_file(): void
    {
        self::assertSame('http://ex.com/a~%2FAb?x=~', MediaUrl::normalize('HTTP://Ex.COM:80/a%7e%2f%41b?x=%7E#frag'));
        self::assertSame(MediaUrl::normalize('https://x.test/~a'), MediaUrl::normalize('https://x.test/%7Ea'));
    }

    public function test_normalize_refuses_what_the_guard_refuses(): void
    {
        foreach (['ftp://x.test/a.png', 'https://user:pw@x.test/a.png', 'not a url', 'https://x.test/' . str_repeat('a', 2100)] as $bad) {
            try {
                MediaUrl::normalize($bad);
                self::fail($bad);
            } catch (MediaError $e) {
                self::assertSame('invalid_media_url', $e->errorCode, $bad);
            }
        }
    }

    public function test_resolve_follows_rfc_3986(): void
    {
        $cases = [
            ['pics/sun.png', 'http://h:1/news/', 'http://h:1/news/pics/sun.png'],
            ['../a?b#c', 'http://h/x/y/z', 'http://h/x/a?b#c'],
            ['//cdn.x/i.png', 'http://h/', 'http://cdn.x/i.png'],
            ['?q', 'http://h/p/f', 'http://h/p/f?q'],
            ['/abs/./x/../y', 'http://h/p', 'http://h/abs/y'],
            ['more/today', 'http://h', 'http://h/more/today'],
            ['#f', 'http://h/a?q', 'http://h/a?q#f'],
            ['mailto:a@b.c', 'http://h/', 'mailto:a@b.c'],
        ];
        foreach ($cases as [$ref, $base, $expected]) {
            self::assertSame($expected, MediaUrl::resolve($ref, $base), $ref);
        }
    }

    public function test_resolve_without_a_base(): void
    {
        self::assertSame('https://cdn.x/i.png', MediaUrl::resolve('//cdn.x/i.png', null));
        self::assertNull(MediaUrl::resolve('pics/a.png', null));
        self::assertSame('https://x.test/a', MediaUrl::resolve('https://x.test/a', null));
    }
}
