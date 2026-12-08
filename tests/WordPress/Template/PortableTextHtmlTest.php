<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Links and images in a `portableText` field's HTML under WordPress's own sanitiser (parity slice 9, spec I14, I15;
 * fix round 1, I1): each image's source is chosen on the raw HTML, before `wp_kses_post` drops what it doesn't allow.
 */
final class PortableTextHtmlTest extends TestCase
{
    private const BASE = 'https://news.test/a/';

    /**
     * @param  array<string, mixed> $options
     * @return array{html: ?string, errors: list<array{code: string, message: string}>,
     *     warnings: list<array{code: string, message: string}>}
     */
    private static function convert(string $html, array $options = []): array
    {
        return (new PortableTextHtml())->convert($html, $options + ['format' => 'html', 'baseUrl' => self::BASE]);
    }

    public function test_a_lazy_image_takes_its_real_source_over_a_data_placeholder(): void
    {
        $out = self::convert(
            '<p><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" data-src="//cdn.test/lazy.png" alt="Lazy">'
            . '<img data-lazy-src="pics/l.png" src="data:image/png;base64,iVBORw0KGgo=" class="lazy"></p>',
        );

        self::assertSameHtml(
            '<p><img src="https://cdn.test/lazy.png" alt="Lazy"><img src="https://news.test/a/pics/l.png" class="lazy"></p>',
            $out['html'],
        );
        self::assertSame([], $out['warnings']);
    }

    public function test_srcset_gives_way_to_one_source(): void
    {
        $out = self::convert(
            '<p><img src="pics/A%7e.png#x" srcset="pics/a-2x.png 2x" sizes="50vw" alt="  Sun  ">'
            . '<img srcset="b-480.png 480w, b-960.png 960w, b-720.png 720w" alt="Wide">'
            . '<img src="data:image/gif;base64,R0lGOD" data-srcset="c-1x.png 1x, c-2x.png 2x"></p>',
        );

        self::assertSameHtml(
            '<p><img src="https://news.test/a/pics/A~.png" alt="Sun"><img src="https://news.test/a/b-960.png" alt="Wide">'
            . '<img src="https://news.test/a/c-2x.png"></p>',
            $out['html'],
        );
        self::assertSame([], $out['warnings'], 'srcset and sizes go on purpose: no removed_markup');
    }

    public function test_a_noscript_fallback_gives_one_image(): void
    {
        // WP Rocket's lazy markup, then lazysizes' and a3 Lazy Load's.
        $rocket = self::convert(
            '<p>A <img src="data:image/svg+xml,%3Csvg%3E%3C/svg%3E" data-lazy-src="https://cdn.test/a.jpg" alt="A">'
            . '<noscript><img src="https://cdn.test/a.jpg" alt="A"></noscript> b</p>',
        );
        $lazysizes = self::convert(
            '<p><img data-src="pics/b.jpg" class="lazyload" src="data:image/gif;base64,R0lGOD" alt="B">'
            . '<NoScript><img src="pics/b.jpg" alt="B"></NoScript></p>'
            . '<p><img class="lazy lazy-hidden" src="data:image/gif;base64,R0lGOD" data-src="pics/c.jpg">'
            . '<noscript><p><img class="lazy" src="pics/c.jpg"></p></noscript></p>',
        );

        self::assertSameHtml('<p>A <img src="https://cdn.test/a.jpg" alt="A"> b</p>', $rocket['html']);
        self::assertSameHtml(
            '<p><img class="lazyload" src="https://news.test/a/pics/b.jpg" alt="B"></p>'
            . '<p><img class="lazy lazy-hidden" src="https://news.test/a/pics/c.jpg"></p>',
            $lazysizes['html'],
        );
        self::assertSame(
            [['code' => 'removed_markup', 'message' => 'Removed markup WordPress does not allow: <noscript>']],
            $rocket['warnings'],
        );
    }

    public function test_images_inside_active_content_are_left_out_with_it(): void
    {
        $source = '<p>a</p><script><img src="https://t.test/x.png"></script>'
            . '<style><img src="data:image/png;base64,AA" data-src="https://t.test/y.png"></style>'
            . '<iframe src="https://v.test/"><img src="/rel.png"></iframe>'
            . '<object data="m.swf"><object><img src="https://t.test/z.png"></object><embed src="e.swf"></object>'
            . '<template><template><img src="https://t.test/t.png"></template><img src="https://t.test/u.png"></template>'
            . '<svg><svg/><image href="https://t.test/s.png"/></svg>'
            . '<form><input type="image" src="https://t.test/f.png"><button><img src="https://t.test/b.png"></button></form>'
            . '<p>b <img src="https://t.test/kept.png"></p>';

        foreach (['import' => '<p>a</p><p>b <img src="https://t.test/kept.png"></p>', 'skip' => '<p>a</p><p>b </p>'] as $images => $want) {
            $out = self::convert($source, ['images' => $images]);

            self::assertSame($want, $out['html'], $images);
            self::assertSame([[
                'code' => 'removed_markup',
                'message' => 'Removed markup WordPress does not allow: <script>, <style>, <iframe>, <object>, <template>, '
                    . '<svg>, <form>',
            ]], $out['warnings'], $images);
        }
    }

    public function test_active_content_is_reported_and_fails_on_request(): void
    {
        $source = '<p onclick="x()">Hi</p><script>alert(1)</script><iframe src="x"></iframe>';

        $warned = self::convert($source);
        $failed = self::convert($source, ['unknownMarkup' => 'fail']);
        $empty = self::convert('<script>x()</script>');

        self::assertSame('<p>Hi</p>', $warned['html']);
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Removed markup WordPress does not allow: <script>, <iframe>, onclick on <p>',
        ]], $warned['warnings']);
        self::assertNull($failed['html']);
        self::assertSame('unknown_markup', $failed['errors'][0]['code'] ?? null);
        self::assertNull($empty['html'], 'markup that leaves nothing is empty');
    }

    public function test_an_unclosed_active_element_takes_the_rest_of_the_html(): void
    {
        $noscript = self::convert('<p>a</p><noscript><p>b <img src="https://t.test/x.png"></p>');
        $script = self::convert('<p>a</p><script>let x = 1;<img src="https://t.test/x.png">');

        self::assertSame('<p>a</p>', $noscript['html']);
        self::assertStringStartsWith('<p>a</p>', (string) $script['html']);
        self::assertStringNotContainsString('<img', (string) $script['html'], 'an image the importer did not read never stays');
    }

    public function test_an_image_the_pipeline_did_not_read_does_not_survive_the_sanitiser(): void
    {
        $sneaky = new PortableTextHtml(
            static fn (string $html): string => wp_kses_post($html) . '<img src="https://evil.test/x.png" alt="x">',
        );

        $out = $sneaky->convert('<p>a <img src="https://t.test/a.png"></p>', ['format' => 'html']);
        $skipped = $sneaky->convert('<p>a</p>', ['format' => 'html', 'images' => 'skip']);

        self::assertSame('<p>a <img src="https://t.test/a.png"></p>', $out['html']);
        self::assertSame([[
            'code' => 'image_dropped',
            'message' => 'Left out 1 image the importer did not read',
        ]], $out['warnings']);
        self::assertSame('<p>a</p>', $skipped['html']);
    }

    public function test_srcset_urls_may_hold_commas(): void
    {
        $out = self::convert(
            '<p><img srcset="https://res.test/c_scale,w_480/x.jpg 480w, https://res.test/c_scale,w_960/x.jpg 960w,'
            . 'https://res.test/c_scale,w_720/x.jpg 720w"><img srcset="one.jpg,, two,x.jpg 2x"></p>',
        );

        self::assertSame(
            '<p><img src="https://res.test/c_scale,w_960/x.jpg"><img src="https://news.test/a/two,x.jpg"></p>',
            $out['html'],
        );
    }

    public function test_a_data_image_without_another_source_is_dropped(): void
    {
        $out = self::convert('<p>A <img src="data:image/gif;base64,R0lGOD" alt="Dot"> b</p>');

        self::assertSame('<p>A  b</p>', $out['html']);
        self::assertSame([[
            'code' => 'image_dropped',
            'message' => 'invalid_media_url: data:image/gif;base64,R0lGOD: The URL scheme "data:" is not allowed; use http '
                . 'or https',
        ]], $out['warnings']);
    }

    public function test_relative_links_resolve_against_base_url_or_lose_their_address(): void
    {
        $source = '<p><a href="more/today">More</a> <a href="//cdn.test/x">Cdn</a> <a href="#top">Top</a> '
            . '<a href="https://y.test/">Y</a></p>';

        $based = self::convert($source, ['baseUrl' => 'http://news.test/a/']);
        self::assertSame(
            '<p><a href="http://news.test/a/more/today">More</a> <a href="http://cdn.test/x">Cdn</a> '
            . '<a href="#top">Top</a> <a href="https://y.test/">Y</a></p>',
            $based['html'],
        );
        self::assertSame([], $based['warnings']);

        $bare = (new PortableTextHtml())->convert($source, ['format' => 'html']);
        self::assertSame(
            '<p><a>More</a> <a href="https://cdn.test/x">Cdn</a> <a href="#top">Top</a> <a href="https://y.test/">Y</a></p>',
            $bare['html'],
        );
        self::assertSame([[
            'code' => 'link_dropped',
            'message' => 'Kept the text of 1 link without the address: a relative address needs the mapping\'s baseUrl',
        ]], $bare['warnings']);
    }

    public function test_images_skip_leaves_them_out(): void
    {
        $out = self::convert('<p>A <img src="https://x.test/a.png"> b</p>', ['images' => 'skip']);

        self::assertSame('<p>A  b</p>', $out['html']);
        self::assertSame([], $out['warnings']);
    }

    public function test_invalid_images_drop_or_fail_and_long_alt_is_cut(): void
    {
        $source = '<p><img src="pics/a.png"><img src="ftp://x.test/b.png"><img src="https://x.test/c.png" alt="'
            . str_repeat('a', 1001) . '"></p>';

        $dropped = (new PortableTextHtml())->convert($source, ['format' => 'html']);
        self::assertSameHtml('<p><img src="https://x.test/c.png" alt="' . str_repeat('a', 1000) . '"></p>', $dropped['html']);
        self::assertSame([
            ['code' => 'alt_truncated', 'message' => 'Cut the alt text of 1 image to 1000 characters'],
            ['code' => 'image_dropped', 'message' => 'invalid_media_url: pics/a.png: A relative URL needs the mapping\'s baseUrl'],
            [
                'code' => 'image_dropped',
                'message' => 'invalid_media_url: ftp://x.test/b.png: The URL scheme "ftp:" is not allowed; use http or https',
            ],
        ], $dropped['warnings']);

        $failed = (new PortableTextHtml())->convert($source, ['format' => 'html', 'imageErrors' => 'fail']);
        self::assertNull($failed['html']);
        self::assertSame(['invalid_media_url', 'invalid_media_url'], array_column($failed['errors'], 'code'));
    }

    public function test_markdown_images_resolve_too(): void
    {
        $out = (new PortableTextHtml())->convert('![Sun](sun.png)', ['format' => 'markdown', 'baseUrl' => 'https://news.test/']);

        self::assertSameHtml("<p><img src=\"https://news.test/sun.png\" alt=\"Sun\" /></p>\n", $out['html']);
    }

    public function test_html_with_links_is_kept_as_written_and_unsafe_markdown_links_are_cleaned(): void
    {
        $kept = (new PortableTextHtml())->convert('<p>A <a href="https://x.test/">link</a> &amp; text</p>', ['format' => 'html']);
        self::assertSame('<p>A <a href="https://x.test/">link</a> &amp; text</p>', $kept['html']);
        self::assertSame([], $kept['warnings']);

        $markdown = (new PortableTextHtml())->convert('Some [a link](javascript:alert(1)).', ['format' => 'markdown']);
        self::assertIsString($markdown['html']);
        self::assertStringNotContainsString('javascript:', $markdown['html']);
    }

    public function test_a_dropped_image_after_a_thousand_links_keeps_the_next_image(): void
    {
        $out = self::convert('<p>' . str_repeat('<a href="r">l</a>', 1000)
            . '<img src="data:image/gif;base64,R0lGOD"><img src="/real.png" alt="Real"></p>');

        self::assertStringContainsHtml('<img src="https://news.test/real.png" alt="Real">', (string) $out['html']);
        self::assertSame(1000, substr_count((string) $out['html'], '<a href="https://news.test/a/r">'));
        self::assertSame(['image_dropped'], array_column($out['warnings'], 'code'), 'only the data: image');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rawTextNames(): array
    {
        $names = ['script', 'style', 'iframe', 'noembed', 'noframes', 'xmp', 'textarea', 'title'];

        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    #[DataProvider('rawTextNames')]
    public function test_an_unclosed_raw_text_element_is_cut_to_the_end(string $name): void
    {
        // parse5 reads an unclosed raw-text element to the end of the input (Task 12 re-review N11): nothing after it
        // reaches kses, links or images.
        $out = self::convert('<p>a</p><' . $name . '>x <video src="https://t.test/a.mp4"></video><button>Buy</button>'
            . '<a href="/rel">r</a><img src="https://t.test/i.png"><p>rest of post</p>');

        self::assertSame('<p>a</p>', $out['html']);
        self::assertSame([], $out['errors']);
        self::assertSame(
            [['code' => 'removed_markup', 'message' => 'Removed markup WordPress does not allow: <' . $name . '>']],
            $out['warnings'],
        );
    }

    public function test_an_unclosed_element_removed_to_the_end_before_an_unclosed_raw_text_element(): void
    {
        // Fix round 1, M4: the form's removal already reaches the end, so the cut has nothing left to do.
        $out = self::convert('<p>Intro</p><form><input name=q><style>.x{}');

        self::assertSame('<p>Intro</p>', $out['html']);
        self::assertSame([], $out['errors']);
        self::assertNotSame([], $out['warnings']);
        self::assertSame(['removed_markup'], array_values(array_unique(array_column($out['warnings'], 'code'))));
    }

    // allowedTags (Task 25, template-format.md §5; EmDash Task 36 and Ruling 40). The shared cases are in
    // AllowedTagsCasesTest.

    public function test_tag_outside_list_unwrapped_text_kept_removed_markup(): void
    {
        $out = self::convert('<h2>Hi</h2><p>x <span>y</span></p><H3 class="t">z</H3>', ['allowedTags' => ['p']]);

        self::assertSame('Hi <p>x y</p>z ', $out['html']);
        self::assertSame([], $out['errors']);
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Kept the text of 3 elements outside allowedTags',
        ]], $out['warnings'], 'one warning, however many tags were unwrapped');
    }

    public function test_unknown_markup_fail_fails_record(): void
    {
        $failed = self::convert('<h2>Hi</h2><p>x</p>', ['allowedTags' => ['p'], 'unknownMarkup' => 'fail']);
        $clean = self::convert('<p>x</p>', ['allowedTags' => ['p'], 'unknownMarkup' => 'fail']);

        self::assertNull($failed['html']);
        self::assertSame([[
            'code' => 'unknown_markup',
            'message' => 'Kept the text of 1 element outside allowedTags',
        ]], $failed['errors']);
        self::assertSame([], $failed['warnings']);
        self::assertSame(['html' => '<p>x</p>', 'errors' => [], 'warnings' => []], $clean);
    }

    public function test_allowed_tags_narrow_kses(): void
    {
        // The listed tags keep wp_kses_post's attributes for them, and lose the rest as without allowedTags.
        $out = self::convert(
            '<p class="lead" onclick="x()">a <a href="https://x.test/" title="T" target="_blank">b</a> '
            . '<strong class="s">c</strong></p>',
            ['allowedTags' => ['p', 'a']],
        );

        self::assertSameHtml(
            '<p class="lead">a <a href="https://x.test/" title="T" target="_blank">b</a> c</p>',
            $out['html'],
        );
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Kept the text of 1 element outside allowedTags; removed markup WordPress does not allow: '
                . 'onclick on <p>',
        ]], $out['warnings']);
    }

    public function test_never_widens_wp_kses_post(): void
    {
        $narrow = static function (array $tags, string $context): array {
            if ('post' === $context) {
                unset($tags['u']);
            }
            return $tags;
        };
        add_filter('wp_kses_allowed_html', $narrow, 10, 2);
        try {
            $out = self::convert('<p><u>a</u> <s>b</s></p>', ['allowedTags' => ['p', 'u']]);
        } finally {
            remove_filter('wp_kses_allowed_html', $narrow, 10);
        }

        self::assertSame('<p>a b</p>', $out['html'], 'a tag wp_kses_post removes stays removed when listed');
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Kept the text of 1 element outside allowedTags; removed markup WordPress does not allow: <u>',
        ]], $out['warnings']);
    }

    public function test_unwrapped_blocks_leave_one_space_and_inline_tags_none(): void
    {
        // Ruling 40: words never join where a block or line-breaking element was unwrapped.
        $out = self::convert(
            '<ul><li>one</li><li>t<b>w</b>o</li></ul><div>a<br>b</div><table><tr><td>c</td><td>d</td></tr></table>e',
            ['allowedTags' => []],
        );

        self::assertSame('one t' . 'wo  a b c d    e', $out['html']);
    }

    public function test_elements_left_open_end_where_the_parser_ends_them(): void
    {
        $out = self::convert('<p>one<p>two<ul><li>a<li>b</ul><dl><dt>c<dd>d</dl>', ['allowedTags' => []]);

        self::assertSame('one two a b  c d  ', $out['html']);
        self::assertSame(
            'Kept the text of 8 elements outside allowedTags',
            $out['warnings'][0]['message'] ?? null,
        );
    }

    public function test_unwrapped_br_inside_kept_pre_is_a_newline(): void
    {
        $out = self::convert('<pre>one<br>two<BR/>three<span><br></span>four<div>5</div></pre>a<br>b', [
            'allowedTags' => ['pre'],
        ]);

        self::assertSame("<pre>one\ntwo\nthree\nfour5</pre>a b", $out['html']);
        self::assertSame('Kept the text of 6 elements outside allowedTags', $out['warnings'][0]['message'] ?? null);
    }

    public function test_active_content_goes_with_its_text_and_is_counted(): void
    {
        $out = self::convert(
            '<h2>a</h2><script>x()</script><iframe>inner</iframe><form><input>fx</form><noscript><img src="https://t.test/i.png"></noscript>',
            ['allowedTags' => ['p', 'img']],
        );

        self::assertSame('a ', $out['html']);
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Kept the text of 1 element outside allowedTags; removed 4 elements of active content with '
                . 'its text',
        ]], $out['warnings']);
    }

    public function test_an_image_outside_the_list_is_left_out_before_its_address_is_read(): void
    {
        $out = self::convert('<p><img src="pics/a.png"><a href="rel">r</a> t</p>', [
            'allowedTags' => ['p'],
            'baseUrl' => null,
        ]);

        self::assertSame('<p>r t</p>', $out['html']);
        self::assertSame(['removed_markup'], array_column($out['warnings'], 'code'), 'no image_dropped, no link_dropped');
    }
    /**
     * @return array<string, array{string, list<string>, string}>
     */
    public static function keptElementsEndedByUnwrappedTags(): array
    {
        return [
            'p ended by an unwrapped list' => ['<p>See:<ul><li>one</li></ul>', ['p', 'strong', 'em'], '<p>See:</p>one  '],
            'p ended by an unwrapped div' => ['<p>Intro<div>Body</div>', ['p'], '<p>Intro</p>Body '],
            'heading ended by a heading' => ['<h2>Title<h3>Sub', ['h2'], '<h2>Title</h2>Sub '],
            'p ended by an unwrapped closer' => ['<div><p>a</div>b', ['p'], '<p>a</p> b'],
            'li ended by an li, a p left open' => ['<ul><li>a<li>b</ul><p>c', ['li', 'p'], '<li>a</li><li>b</li> <p>c</p>'],
        ];
    }

    /**
     * Fix round 1, I1: a kept element ends where the parser ends it, so the unwrapped text after it stays outside it.
     *
     * @param list<string> $allowed
     */
    #[DataProvider('keptElementsEndedByUnwrappedTags')]
    public function test_a_kept_element_ended_at_an_unwrapped_tag_is_closed_there(
        string $html,
        array $allowed,
        string $expected,
    ): void {
        self::assertSame($expected, self::convert($html, ['allowedTags' => $allowed])['html']);
    }

    public function test_a_stray_closer_of_a_listed_tag_goes(): void
    {
        $out = self::convert('a</strong>b</br>c<em>d</em></strong>e<span>f</span>', [
            'allowedTags' => ['strong', 'br', 'em'],
        ]);
        $kept = self::convert('a</br>b<em>c</em>', ['allowedTags' => ['br', 'em']]);

        // As parse5 reads them: ignored before the first opener (`</br>` too), and a closer with nothing open after it.
        self::assertSame('abc<em>d</em>ef', $out['html']);
        self::assertSame('ab<em>c</em>', $kept['html'], 'also when every tag is listed');
        // Fix round 2, N2: a `</p>` before the first opener too, though the browser would read an empty paragraph.
        self::assertSame('xy', self::convert('x</p>y', ['allowedTags' => ['p']])['html']);
        self::assertStringEndsWith(
            'xy<p>z</p>',
            (string) self::convert('<!-- <p> -->x</p>y<p>z</p>', ['allowedTags' => ['p']])['html'],
            'an opener in a comment is no opener',
        );
    }

    public function test_nesting_past_256_fails_the_field_fast(): void
    {
        // Fix round 1, I2: EmDash's MAX_PORTABLE_TEXT_NESTING, so a deep value can't take the step budget.
        $started = microtime(true);
        $deep = self::convert(str_repeat('<div>', 5000) . 'x', ['allowedTags' => ['p']]);
        $elapsed = microtime(true) - $started;

        self::assertSame(['html' => null, 'errors' => [[
            'code' => 'portable_text_too_complex',
            'message' => 'The markup nests more than 256 elements deep',
        ]], 'warnings' => []], $deep);
        self::assertLessThan(1.0, $elapsed);
        self::assertSame([], self::convert(str_repeat('<div>', 256) . 'x', ['allowedTags' => ['p']])['errors']);
        self::assertSame(
            'portable_text_too_complex',
            self::convert(str_repeat('<blockquote><b>', 129) . 'x', ['allowedTags' => ['blockquote', 'b']])['errors'][0]['code'] ?? null,
            'kept elements count too',
        );
    }

    public function test_deep_markup_within_the_limit_stays_fast(): void
    {
        // 512 KiB of 256-deep nesting, over and over: each opener looks at most 256 elements back.
        $block = str_repeat('<div>', 256) . 'x' . str_repeat('</div>', 256);
        $html = str_repeat($block, (int) floor(512 * 1024 / strlen($block)));
        $started = microtime(true);
        $out = self::convert($html, ['allowedTags' => ['p']]);

        self::assertSame([], $out['errors']);
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function test_a_raw_less_than_beside_an_unwrapped_tag_stays_text(): void
    {
        // Fix round 1, M1: removing the tag must not let the `<` before it start a new one.
        $lost = self::convert('<p>a <<b>b</b> c</p>', ['allowedTags' => ['p']]);
        $link = self::convert('x<<span></span>a href="https://x.test/">y', ['allowedTags' => ['p', 'a']]);

        self::assertSame('<p>a &lt;b c</p>', $lost['html']);
        self::assertSame('x&lt;a href="https://x.test/"&gt;y', $link['html']);
        // Fix round 2, N1: a text token that is only the `<`.
        self::assertSame(
            ['html' => '<p>&lt;x</p>', 'errors' => [], 'warnings' => [[
                'code' => 'removed_markup',
                'message' => 'Kept the text of 1 element outside allowedTags',
            ]]],
            self::convert('<p><<b>x</b></p>', ['allowedTags' => ['p']]),
        );
        self::assertSame('&lt;x', self::convert('<<b>x</b>', ['allowedTags' => ['p']])['html']);
    }

    public function test_an_unwrapped_br_first_in_a_kept_pre_keeps_its_newline(): void
    {
        // Fix round 1, M2: the parser drops a newline straight after `<pre>`, so the br's needs another before it.
        self::assertSame("<pre>\n\ntwo</pre>", self::convert('<pre><br>two</pre>', ['allowedTags' => ['pre']])['html']);
        self::assertSame(
            "<pre>\n\ntwo</pre>",
            self::convert('<pre><span><br></span>two</pre>', ['allowedTags' => ['pre']])['html'],
        );
        self::assertSame("<pre>a\nb</pre>", self::convert('<pre>a<br>b</pre>', ['allowedTags' => ['pre']])['html']);
        // Fix round 2, N3: an unwrapped element that left nothing doesn't end the start of the `pre`; a kept one does.
        self::assertSame(
            "<pre>\n\ntwo</pre>",
            self::convert('<pre><span></span><br>two</pre>', ['allowedTags' => ['pre']])['html'],
        );
        self::assertSame(
            "<pre><em></em>\ntwo</pre>",
            self::convert('<pre><em></em><br>two</pre>', ['allowedTags' => ['pre', 'em']])['html'],
        );
    }

    public function test_nesting_past_256_fails_every_html_field(): void
    {
        // Ruling 46 (template-format.md §5 "Nesting"): with or without allowedTags, as EmDash's parser does.
        $tooDeep = [
            'code' => 'portable_text_too_complex',
            'message' => 'The markup nests more than 256 elements deep',
        ];
        $started = microtime(true);
        $html = self::convert(str_repeat('<div>', 5000) . 'x');
        $markdown = self::convert(str_repeat('<div>', 5000) . 'x', ['format' => 'markdown']);
        $elapsed = microtime(true) - $started;

        self::assertSame(['html' => null, 'errors' => [$tooDeep], 'warnings' => []], $html);
        self::assertSame(['html' => null, 'errors' => [$tooDeep], 'warnings' => []], $markdown);
        self::assertLessThan(1.0, $elapsed);
        self::assertSame([], self::convert(str_repeat('<div>', 256) . 'x')['errors']);
        self::assertSame(
            [$tooDeep],
            self::convert('<object>' . str_repeat('<div>', 256) . 'x</object>')['errors'],
            'counted before active content goes',
        );
        self::assertSame(
            [$tooDeep],
            self::convert('<object>' . str_repeat('<div>', 256) . 'x</object>', ['allowedTags' => ['p']])['errors'],
            'also with allowedTags',
        );
        // Fix round 3, I1: few tags, but parse5 adds a `tbody` and `tr` for each cell (400 open).
        foreach (['html', 'markdown'] as $format) {
            self::assertSame(
                ['html' => null, 'errors' => [$tooDeep], 'warnings' => []],
                self::convert(str_repeat('<table><td>', 100) . 'x', [
                    'format' => $format,
                    'allowedTags' => ['table', 'td'],
                ]),
                "implied table parts with every tag listed ($format)",
            );
        }
        self::assertSame(
            [],
            self::convert('<noscript>' . str_repeat('<div>', 300) . 'x</noscript><p>y</p>')['errors'],
            'noscript holds text, as a browser with scripting on reads it',
        );
        self::assertSame(
            [],
            self::convert(str_repeat('<p>a<br><img src="https://t.test/i.png">', 400))['errors'],
            'void elements and elements the parser ends don\'t count',
        );
        self::assertSame(
            [],
            self::convert(str_repeat('<div>', 5000) . 'x', ['format' => 'text'])['errors'],
            '"text" has no limit',
        );
    }

    public function test_html_comments_are_dropped_before_kses(): void
    {
        // EmDash's parser drops a comment with what is written inside it; kses would show it as escaped text.
        self::assertSame(['html' => '<p>ac</p>', 'errors' => [], 'warnings' => []], self::convert('<p>a<!-- <p>b</p> -->c</p>'));
        self::assertSame(
            ['html' => '<h2>t</h2><p>x</p>', 'errors' => [], 'warnings' => []],
            self::convert('<h2>t</h2><!-- note --><p>x</p>'),
        );
        self::assertSame(
            ['html' => '<p>a</p>', 'errors' => [], 'warnings' => []],
            self::convert('<p>a</p><!-- <p>b</p>'),
            'a comment left open runs to the end',
        );
        self::assertSame(
            ['html' => '<p>abc</p>', 'errors' => [], 'warnings' => []],
            self::convert('<p>a<!x>b<?pi?>c</p>'),
            'bogus comments go too',
        );
        $markdown = self::convert("a\n\n<!-- <p>hidden</p> -->\n\nb", ['format' => 'markdown']);
        self::assertSame([[], []], [$markdown['errors'], $markdown['warnings']]);
        self::assertStringNotContainsString('hidden', (string) $markdown['html']);
        self::assertStringNotContainsString('&lt;', (string) $markdown['html']);
        self::assertNull(self::convert('<!-- only a note -->')['html'], 'a comment alone leaves nothing');
        $fail = self::convert('<p>a<!-- x --></p>', ['unknownMarkup' => 'fail']);
        self::assertSame(['<p>a</p>', []], [$fail['html'], $fail['errors']], 'a comment is no unknown markup');
        self::assertSame(
            '<pre>a  b</pre>',
            self::convert('<pre>a <!-- x --> b</pre>')['html'],
            'the text around it is kept as written',
        );
        // A comment-like run inside an attribute or raw text is no comment.
        self::assertStringContainsString('!-- x --', (string) self::convert('<p title="<!-- x -->">y</p>')['html']);
    }

    /**
     * The tokens the HTML parser reads as a comment or ignores, in a mapping without `allowedTags`. WordPress 7.1 reads
     * `<?php ?>` as a processing instruction, earlier versions as a bogus comment; parse5 (EmDash) as a bogus comment.
     * A bogus comment ends at the first `>`, so what follows a `>` inside CDATA is text, as in EmDash.
     *
     * @return array<string, array{string, string}>
     */
    public static function nonContent(): array
    {
        return [
            'processing instruction' => ['<p>a<?php echo 1; ?>b</p>', '<p>ab</p>'],
            'processing instruction, no ?' => ['<p>a<?php echo 1;>b</p>', '<p>ab</p>'],
            'xml declaration and other targets' => ['<?xml version="1.0"?><p>a<?x-y z?>b<?_ ?>c</p>', '<p>abc</p>'],
            'processing instruction left open' => ['<p>a</p><?php echo 1;', '<p>a</p>'],
            'short comments' => ['<p>a<!-->b<!--->c<!---->d</p>', '<p>abcd</p>'],
            'comment ended by --!>' => ['<p>a<!-- <b>x</b> --!>b</p>', '<p>ab</p>'],
            'conditional comment' => ['<!--[if IE]><p>old</p><![endif]--><p>a</p>', '<p>a</p>'],
            'downlevel-revealed conditional' => ['<![if !IE]><p>b</p><![endif]>', '<p>b</p>'],
            'cdata' => ['<p>a<![CDATA[x]]>b</p>', '<p>ab</p>'],
            'cdata ends at its first >' => ['<p>a<![CDATA[ <b>x</b> ]]>b</p>', '<p>ax</b> ]]&gt;b</p>'],
            'doctype' => ['<!DOCTYPE html><p>a</p>', '<p>a</p>'],
            'closer comments' => ['<p>a</3>b</>c</ x>d</p>', '<p>abcd</p>'],
            // WordPress 6.5 reads `</3>` up to the next `>`, or stops at it as unfinished when there is none.
            'one-character closer comments' => ['<p>a</3><b>b</b></ >c</p><p>d</p></3>e', '<p>a<b>b</b>c</p><p>d</p>e'],
            'markdown processing instruction' => ["a <?php echo 1; ?> b\n", "<p>a  b</p>\n"],
        ];
    }

    #[DataProvider('nonContent')]
    public function test_non_content_tokens_are_dropped_before_kses(string $html, string $expected): void
    {
        $format = str_starts_with($html, 'a <?php') ? 'markdown' : 'html';
        $out = self::convert($html, ['format' => $format]);

        self::assertSame([$expected, [], []], [$out['html'], $out['errors'], $out['warnings']]);
    }
}
