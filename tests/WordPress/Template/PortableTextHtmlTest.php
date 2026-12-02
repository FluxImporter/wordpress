<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Template;

use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Tests\WordPress\TestCase;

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

        self::assertSame(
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

        self::assertSame(
            '<p><img src="https://news.test/a/pics/A~.png" alt="Sun"><img src="https://news.test/a/b-960.png" alt="Wide">'
            . '<img src="https://news.test/a/c-2x.png"></p>',
            $out['html'],
        );
        self::assertSame([], $out['warnings'], 'srcset and sizes go on purpose: no removed_markup');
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
        self::assertSame('<p><img src="https://x.test/c.png" alt="' . str_repeat('a', 1000) . '"></p>', $dropped['html']);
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

        self::assertSame("<p><img src=\"https://news.test/sun.png\" alt=\"Sun\" /></p>\n", $out['html']);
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
}
