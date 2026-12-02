<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\HtmlImages;
use PHPUnit\Framework\TestCase;

/**
 * Images in a `portableText` field's HTML (parity slice 9, spec I14): listed once each, then pointed at their
 * attachments or left out.
 */
final class HtmlImagesTest extends TestCase
{
    private const HTML = '<p><img src="https://x.test/a.png" alt="First" /> and <img class="big" src="https://x.test/a.png">'
        . ' and <img src="https://x.test/b.png" alt=""> and <img src="https://x.test/c.png"></p>';

    public function test_urls_lists_each_image_once_with_its_first_alt(): void
    {
        self::assertSame([
            'https://x.test/a.png' => 'First',
            'https://x.test/b.png' => null,
            'https://x.test/c.png' => null,
        ], HtmlImages::urls(self::HTML));
    }

    public function test_rewrite_points_stored_images_at_their_attachment_and_drops_failed_ones(): void
    {
        $out = HtmlImages::rewrite(
            self::HTML,
            ['https://x.test/a.png' => ['id' => 7, 'src' => 'https://site.test/up/a.png?v=1&w=2']],
            ['https://x.test/b.png' => true],
        );

        self::assertSame(
            '<p><img src="https://site.test/up/a.png?v=1&amp;w=2" alt="First" class="wp-image-7" /> and '
            . '<img class="big wp-image-7" src="https://site.test/up/a.png?v=1&amp;w=2"> and  and '
            . '<img src="https://x.test/c.png"></p>',
            $out,
        );
    }
}
