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

    public function test_a_removal_after_a_thousand_edits_keeps_the_next_tag(): void
    {
        // Core applies its queue once more than 1,000 edits wait (Task 12 re-review N10): never while the tag the walk
        // stands on is removed, or the walk skips the tag after it.
        $tags = new HtmlTags('<p>' . str_repeat('<a title="x">l</a>', 1000) . '<img src="drop"><img src="next"></p>');
        $seen = [];
        while ($tags->next_tag()) {
            if ('A' === $tags->get_tag()) {
                $tags->set_attribute('title', 'y');
            } elseif ('IMG' === $tags->get_tag()) {
                $seen[] = $tags->text('src');
                if ('drop' === $tags->text('src')) {
                    self::assertTrue($tags->removeTag());
                }
            }
        }

        self::assertSame(['drop', 'next'], $seen);
        $html = $tags->get_updated_html();
        self::assertSame(1000, substr_count($html, '<a title="y">'));
        self::assertStringEndsWith('</a><img src="next"></p>', $html);
    }

    public function test_every_non_content_token_is_removed_whole(): void
    {
        // Each of these is one token on WordPress 6.5 to 7.1+, whatever type that version gives it: a processing
        // instruction is a `#processing-instruction` from 7.1, a `#comment` before.
        $html = 'a<!-- c -->b<!-->c<!--->d<!-- x --!>e<?php echo 1; ?>f<?xml version="1.0"?>g<?x-y z?>h<!x>i'
            . '<![CDATA[x]]>j<![if !IE]>k<![endif]>l</3>m</>n</ x>o<!DOCTYPE html>p</ >q';
        [$out, $kept] = self::removeNonContent($html);

        self::assertSame([], $kept);
        self::assertSame('abcdefghijklmnopq', $out);
    }

    public function test_a_one_character_funky_comment_ends_at_its_own_gt(): void
    {
        // WordPress 6.5 reads `</3>` up to the next `>`; what it read past its own is read again.
        self::assertSame(['<p>ab</p>c', []], self::removeNonContent('<p>a</3>b</p>c'));
        self::assertSame(['<p>a<b>b</b>c</p>', []], self::removeNonContent('<p>a</3><b>b</b><!-- x -->c</p>'));
        $tags = new HtmlTags('a</3>b<i>c</i>');
        while ($tags->next_token() && '#funky-comment' !== $tags->get_token_type()) {
            continue;
        }
        self::assertTrue($tags->removeNonContent());
        $unread = $tags->unread();
        self::assertContains($unread, [null, 'b<i>c</i>'], 'only on 6.5');
        self::assertSame(null === $unread ? 'ab<i>c</i>' : 'a', $tags->readHtml());
    }

    public function test_cdata_holding_a_gt_ends_at_it_as_in_emdash(): void
    {
        // A bogus comment ends at the first `>` (the HTML standard, parse5): what follows it is text and markup.
        self::assertSame(['<p>ax</b> ]]>b</p>', []], self::removeNonContent('<p>a<![CDATA[ <b>x</b> ]]>b</p>'));
    }

    public function test_text_is_replaced_after_a_thousand_edits_too(): void
    {
        $tags = new HtmlTags('<p>' . str_repeat('<a title="x">l</a>', 1000) . '<b>{{x}}</b><i>after</i></p>');
        $seen = [];
        while ($tags->next_token()) {
            if ('#tag' === $tags->get_token_type() && 'A' === $tags->get_tag() && ! $tags->is_tag_closer()) {
                $tags->set_attribute('title', 'y');
            } elseif ('#text' === $tags->get_token_type() && '{{x}}' === $tags->token()) {
                self::assertTrue($tags->replaceToken(''));
            } elseif ('#tag' === $tags->get_token_type() && ! $tags->is_tag_closer()) {
                $seen[] = $tags->get_tag();
            }
        }

        self::assertSame(['P', 'B', 'I'], $seen, 'the tag after the replaced text is still visited');
        self::assertStringEndsWith('</a><b></b><i>after</i></p>', $tags->get_updated_html());
    }

    /**
     * The HTML with every non-content token removed, read again after a funky comment WordPress 6.5 read too far or
     * stopped at, and cut at an unfinished token, as `PortableTextHtml` does, and the tokens that weren't removed.
     *
     * @return array{string, list<string>}
     */
    private static function removeNonContent(string $html): array
    {
        $done = '';
        $kept = [];
        $tags = new HtmlTags($html);
        while ($tags->next_token()) {
            $type = (string) $tags->get_token_type();
            if ('#tag' === $type || '#text' === $type) {
                self::assertFalse($tags->removeNonContent(), 'a tag or text is content');
                continue;
            }
            if (! $tags->removeNonContent()) {
                $kept[] = $type . ' ' . $tags->token();
            }
            $unread = $tags->unread();
            if (null !== $unread) {
                $done .= $tags->readHtml();
                $tags = new HtmlTags($unread);
            }
        }
        $cut = $tags->cutIncomplete();
        if (null !== $cut && null !== $cut['unread']) {
            [$rest, $more] = self::removeNonContent($cut['unread']);
            return [$done . $cut['html'] . $rest, [...$kept, ...$more]];
        }

        return [$done . ($cut['html'] ?? $tags->get_updated_html()), $kept];
    }
}
