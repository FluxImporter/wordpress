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
        $out = $this->html->convert('<p>A <strong>bold</strong> &amp; text</p>', ['format' => 'html']);

        self::assertSame('<p>A <strong>bold</strong> &amp; text</p>', $out['html']);
        self::assertSame([], $out['warnings']);
        self::assertSame([], $out['errors']);
    }

    public function test_removed_markup_warns_by_default_and_fails_on_request(): void
    {
        // Active content (`<script>`, `<iframe>`) needs WordPress's HTML API: the real-WordPress suite has it.
        $source = '<p onclick="x()">Hi</p><blink>!</blink><marquee>x</marquee>';

        $warned = $this->html->convert($source, ['format' => 'html']);
        self::assertSame('<p>Hi</p>!x', $warned['html']);
        self::assertSame('removed_markup', $warned['warnings'][0]['code']);
        self::assertStringContainsString('onclick on <p>', $warned['warnings'][0]['message']);
        self::assertStringContainsString('<blink>', $warned['warnings'][0]['message']);
        self::assertStringContainsString('<marquee>', $warned['warnings'][0]['message']);

        $failed = $this->html->convert($source, ['format' => 'html', 'unknownMarkup' => 'fail']);
        self::assertNull($failed['html']);
        self::assertSame('unknown_markup', $failed['errors'][0]['code']);
    }

    public function test_markdown_is_rendered_then_sanitised(): void
    {
        // Links and images need WordPress's HTML API: the real-WordPress suite's PortableTextHtmlTest has them.
        $out = $this->html->convert("# Title\n\nSome *text*.", ['format' => 'markdown']);

        self::assertIsString($out['html']);
        self::assertStringContainsString('<em>text</em>', $out['html']);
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
        self::assertNull($this->html->convert('<blink></blink> ', ['format' => 'html'])['html']);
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
}
