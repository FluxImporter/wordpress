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

    // allowedTags (Task 25, template-format.md §5). Unwrapping a tag needs WordPress's HTML API, so the real-WordPress
    // suite's PortableTextHtmlTest and AllowedTagsCasesTest have those cases; these need no tag unwrapped.

    public function test_allowed_tags_narrow_kses(): void
    {
        $post = [
            'p' => ['class' => true, 'id' => true],
            'a' => ['href' => true, 'title' => true],
            'strong' => [],
            'div' => ['class' => true],
        ];

        self::assertSame(
            ['p' => ['class' => true, 'id' => true], 'a' => ['href' => true, 'title' => true]],
            PortableTextHtml::narrowedTags($post, ['a', 'p', 'p', 'u']),
            'only the tags both lists hold, with the sanitiser\'s attributes, in its order',
        );
        self::assertSame([], PortableTextHtml::narrowedTags($post, []));

        $seen = [];
        $spy = new PortableTextHtml(static function (string $html, ?array $tags = null) use (&$seen): string {
            $seen[] = $tags;

            return $html;
        });
        $spy->convert('<p>a <strong>b</strong></p>', ['format' => 'html', 'allowedTags' => ['strong', 'p', 'p']]);
        $spy->convert('<p>a</p>', ['format' => 'html']);
        $spy->convert("*a*\n", ['format' => 'markdown', 'allowedTags' => ['em', 'p']]);

        self::assertSame([['strong', 'p'], null, ['em', 'p']], $seen, 'the sanitiser gets the list; none without one');
    }

    public function test_never_widens_wp_kses_post(): void
    {
        // A sanitiser whose own list has no <u>: listing u doesn't bring it back.
        $html = new PortableTextHtml(static function (string $html, ?array $tags = null): string {
            $own = ['p', 'strong', 'em', 'br', 'a'];
            $keep = null === $tags ? $own : array_intersect($own, $tags);

            return strip_tags($html, array_map(static fn (string $t): string => '<' . $t . '>', $keep));
        });

        $out = $html->convert('<p><u>a</u> b</p>', ['format' => 'html', 'allowedTags' => ['p', 'u']]);

        self::assertSame('<p>a b</p>', $out['html']);
        self::assertSame([[
            'code' => 'removed_markup',
            'message' => 'Removed markup WordPress does not allow: <u>',
        ]], $out['warnings']);

        $failed = $html->convert('<p><u>a</u> b</p>', [
            'format' => 'html',
            'allowedTags' => ['p', 'u'],
            'unknownMarkup' => 'fail',
        ]);
        self::assertNull($failed['html']);
        self::assertSame('unknown_markup', $failed['errors'][0]['code'] ?? null);
    }
}
