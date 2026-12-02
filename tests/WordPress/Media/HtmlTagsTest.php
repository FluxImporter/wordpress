<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Media\HtmlTags;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * What `HtmlTags` removes (parity slice 9, fix round 2, N3): only a span that holds the whole tag it stands on, as
 * WordPress 6.5 (without the closing `>`) and later versions (with it) bookmark it.
 */
final class HtmlTagsTest extends TestCase
{
    public function test_a_span_is_removed_only_when_it_holds_the_whole_tag(): void
    {
        $html = '<p><img src="a>b.png"/><IMG alt=x><imgx><script>x</script></p>';

        self::assertSame(20, HtmlTags::removable($html, 3, 20, 'IMG'), 'WordPress 6.6+: the span ends with >');
        self::assertSame(20, HtmlTags::removable($html, 3, 19, 'IMG'), 'WordPress 6.5: the span stops before >');
        self::assertSame(11, HtmlTags::removable($html, 23, 10, 'IMG'), 'any case');
        self::assertSame(18, HtmlTags::removable($html, 40, 18, 'SCRIPT'), 'a raw-text element, read whole');
        self::assertNull(HtmlTags::removable($html, 4, 19, 'IMG'), 'not at the tag\'s <');
        self::assertNull(HtmlTags::removable($html, 0, 3, 'IMG'), 'another tag');
        self::assertNull(HtmlTags::removable($html, 34, 6, 'IMG'), 'a longer name');
        self::assertNull(HtmlTags::removable($html, 3, 8, 'IMG'), 'not up to the tag\'s end');
        self::assertNull(HtmlTags::removable($html, 3, 11, 'IMG'), 'up to a > inside a quoted value');
        self::assertNull(HtmlTags::removable($html, 3, 31, 'IMG'), 'more than the tag');
        self::assertNull(HtmlTags::removable($html, 3, 500, 'IMG'), 'past the HTML');
    }

    public function test_removing_an_image_drops_it_whole(): void
    {
        $tags = new HtmlTags('<p>a <img src="x.png" srcset="y.png 2x"> b</p>');
        $removed = [];
        // As every caller does, the walk ends before the HTML is read back.
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $removed[] = $tags->removeImage();
        }

        self::assertSame([true], $removed);
        self::assertSame('<p>a  b</p>', $tags->get_updated_html());
    }
}
