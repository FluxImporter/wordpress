<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\PortableTextHtml;
use PHPUnit\Framework\TestCase;

/**
 * `portableText` on WordPress (D2, spec S8): sanitised HTML with EmDash's codes and source limits.
 */
final class PortableTextHtmlTest extends TestCase
{
    private PortableTextHtml $html;

    protected function setUp(): void
    {
        // Keeps <p>, <a href> and <strong>, as wp_kses_post would; drops everything else.
        $this->html = new PortableTextHtml(static function (string $html): string {
            $html = (string) preg_replace('/<script\b.*?<\/script>/s', '', $html);
            $html = (string) preg_replace('/\s(on\w+)="[^"]*"/', '', $html);

            return strip_tags($html, '<p><a><strong><em><br>');
        });
    }

    public function test_html_kept_as_written_has_no_issue(): void
    {
        $out = $this->html->convert('<p>A <a href="https://x.test/">link</a> &amp; text</p>', ['format' => 'html']);

        self::assertSame('<p>A <a href="https://x.test/">link</a> &amp; text</p>', $out['html']);
        self::assertSame([], $out['warnings']);
        self::assertSame([], $out['errors']);
    }

    public function test_removed_markup_warns_by_default_and_fails_on_request(): void
    {
        $source = '<p onclick="x()">Hi</p><script>alert(1)</script><iframe src="x"></iframe>';

        $warned = $this->html->convert($source, ['format' => 'html']);
        self::assertSame('<p>Hi</p>', $warned['html']);
        self::assertSame('removed_markup', $warned['warnings'][0]['code']);
        self::assertStringContainsString('onclick on <p>', $warned['warnings'][0]['message']);
        self::assertStringContainsString('<script>', $warned['warnings'][0]['message']);
        self::assertStringContainsString('<iframe>', $warned['warnings'][0]['message']);

        $failed = $this->html->convert($source, ['format' => 'html', 'unknownMarkup' => 'fail']);
        self::assertNull($failed['html']);
        self::assertSame('unknown_markup', $failed['errors'][0]['code']);
    }

    public function test_markdown_is_rendered_then_sanitised(): void
    {
        $out = $this->html->convert("# Title\n\nSome *text* and [a link](javascript:alert(1)).", ['format' => 'markdown']);

        self::assertIsString($out['html']);
        self::assertStringContainsString('<em>text</em>', $out['html']);
        self::assertStringNotContainsString('javascript:', $out['html']);
        self::assertSame('removed_markup', $out['warnings'][0]['code']);
        self::assertStringContainsString('<h1>', $out['warnings'][0]['message']);
    }

    public function test_text_becomes_escaped_paragraphs(): void
    {
        $out = $this->html->convert("one <b>\r\ntwo\n\n\n  three  ", ['format' => 'text']);

        self::assertSame("<p>one &lt;b&gt;<br>two</p>\n<p>three</p>", $out['html']);
        self::assertNull($this->html->convert("  \n\n ", ['format' => 'text'])['html']);
    }

    public function test_markup_that_leaves_nothing_is_empty(): void
    {
        self::assertNull($this->html->convert('<script>x()</script>', ['format' => 'html'])['html']);
    }

    public function test_source_limits_are_emdash_s(): void
    {
        $markdown = $this->html->convert(str_repeat('a', 128 * 1024 + 1), ['format' => 'markdown']);
        self::assertSame(
            [['code' => 'portable_text_too_large', 'message' => 'The Markdown is larger than 128 KiB']],
            $markdown['errors'],
        );

        $html = $this->html->convert(str_repeat('a', 512 * 1024 + 1), ['format' => 'html']);
        self::assertSame('The text is larger than 512 KiB', $html['errors'][0]['message']);

        self::assertNull(PortableTextHtml::sourceProblem(str_repeat('a', 512 * 1024), 'text'));
    }

    private static function withImages(): PortableTextHtml
    {
        return new PortableTextHtml(static fn (string $html): string => strip_tags($html, '<p><a><img><strong>'));
    }

    public function test_relative_links_resolve_against_base_url_or_lose_their_address(): void
    {
        $source = '<p><a href="more/today">More</a> <a href="//cdn.test/x">Cdn</a> <a href="#top">Top</a> '
            . '<a href="https://y.test/">Y</a></p>';

        $based = $this->html->convert($source, ['format' => 'html', 'baseUrl' => 'http://news.test/a/']);
        self::assertSame(
            '<p><a href="http://news.test/a/more/today">More</a> <a href="http://cdn.test/x">Cdn</a> '
            . '<a href="#top">Top</a> <a href="https://y.test/">Y</a></p>',
            $based['html'],
        );
        self::assertSame([], $based['warnings']);

        $bare = $this->html->convert($source, ['format' => 'html']);
        self::assertSame(
            '<p><a>More</a> <a href="https://cdn.test/x">Cdn</a> <a href="#top">Top</a> <a href="https://y.test/">Y</a></p>',
            $bare['html'],
        );
        self::assertSame([[
            'code' => 'link_dropped',
            'message' => 'Kept the text of 1 link without the address: a relative address needs the mapping\'s baseUrl',
        ]], $bare['warnings']);
    }

    public function test_images_resolve_and_normalize_for_the_url_map(): void
    {
        $source = '<p><img src="pics/A%7e.png#x" alt="  Sun  " srcset="pics/a-2x.png 2x">'
            . '<img src="data:image/gif;base64,R0lGOD" data-src="//cdn.test/lazy.png"></p>';

        $out = self::withImages()->convert($source, ['format' => 'html', 'baseUrl' => 'https://news.test/a/']);

        self::assertSame(
            '<p><img src="https://news.test/a/pics/A~.png" alt="Sun"><img src="https://cdn.test/lazy.png"></p>',
            $out['html'],
        );
        self::assertSame([], $out['warnings']);
    }

    public function test_images_skip_leaves_them_out(): void
    {
        $out = self::withImages()->convert('<p>A <img src="https://x.test/a.png"> b</p>', ['format' => 'html', 'images' => 'skip']);

        self::assertSame('<p>A  b</p>', $out['html']);
    }

    public function test_invalid_images_drop_or_fail_and_long_alt_is_cut(): void
    {
        $source = '<p><img src="pics/a.png"><img src="ftp://x.test/b.png"><img src="https://x.test/c.png" alt="'
            . str_repeat('a', 1001) . '"></p>';

        $dropped = self::withImages()->convert($source, ['format' => 'html']);
        self::assertSame('<p><img src="https://x.test/c.png" alt="' . str_repeat('a', 1000) . '"></p>', $dropped['html']);
        self::assertSame([
            ['code' => 'alt_truncated', 'message' => 'Cut the alt text of 1 image to 1000 characters'],
            ['code' => 'image_dropped', 'message' => 'invalid_media_url: pics/a.png: A relative URL needs the mapping\'s baseUrl'],
            ['code' => 'image_dropped', 'message' => 'invalid_media_url: ftp://x.test/b.png: The URL scheme "ftp:" is not allowed; use http or https'],
        ], $dropped['warnings']);

        $failed = self::withImages()->convert($source, ['format' => 'html', 'imageErrors' => 'fail']);
        self::assertNull($failed['html']);
        self::assertSame(['invalid_media_url', 'invalid_media_url'], array_column($failed['errors'], 'code'));
    }

    public function test_markdown_images_resolve_too(): void
    {
        $out = self::withImages()->convert('![Sun](sun.png)', ['format' => 'markdown', 'baseUrl' => 'https://news.test/']);

        self::assertSame("<p><img src=\"https://news.test/sun.png\" alt=\"Sun\" /></p>\n", $out['html']);
    }
}
