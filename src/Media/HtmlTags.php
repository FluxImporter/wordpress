<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use ReflectionException;
use ReflectionProperty;
use WP_HTML_Span;
use WP_HTML_Tag_Processor;
use WP_HTML_Text_Replacement;

/**
 * WordPress's HTML API (`WP_HTML_Tag_Processor`) for the importer's own rewrites (parity slice 9, fix round 1, I1 and
 * M1; fix round 2, N2 and N3): it reads and writes attributes as the browser parses them, and adds what the API leaves
 * out, removing what it stands on. As core's own `remove_token()` subclass does, it reads the bookmark's span and adds
 * a text replacement; a span is removed only when it holds the whole tag (`removable()`), so a change in WordPress's
 * internals fails safe. Callers read the HTML back (`get_updated_html()`) only once the walk is done: WordPress 6.5
 * can't re-parse from a token that was removed. Core itself applies its queue in the middle of a walk once more than
 * 1,000 edits wait, so before a removal or a text replacement this class applies the queue itself while the token it
 * stands on is still whole (`FLUSH_AT`; Task 12 re-review N10).
 *
 * Parity slice 10 adds text: `token()` reads the source of the token the processor stands on and `replaceToken()`
 * replaces it (a text node of a block layout), and `cutIncomplete()` cuts the HTML from an unfinished token to its end
 * (Task 12 re-review N11).
 */
final class HtmlTags extends WP_HTML_Tag_Processor
{
    /** The attributes an image's source can come from: what `removeImage()` takes away when it can't remove it. */
    public const IMAGE_SOURCES = ['src', 'srcset', 'data-src', 'data-lazy-src', 'data-srcset', 'data-lazy-srcset'];

    private const BOOKMARK = 'flux-importer-remove';

    /**
     * The token types `removeNonContent()` removes: nothing a reader sees. WordPress 7.1 reads `<?x ...?>` as a
     * `#processing-instruction`, earlier versions as a `#comment`; a version without a type never returns its name.
     */
    public const NON_CONTENT = [
        '#comment',
        '#funky-comment',
        '#presumptuous-tag',
        '#doctype',
        '#cdata-section',
        '#processing-instruction',
    ];

    /** The queued edits applied before a removal: under core's 1,000, with room for the tag's own attribute edits. */
    public const FLUSH_AT = 900;

    /** What a funky comment read past its own `>` left unread (`removeNonContent()`, WordPress 6.5). */
    private ?string $unread = null;

    /**
     * Removes the tag the processor stands on, from the HTML `get_updated_html()` returns: a void element (`<img>`),
     * or one the processor reads whole with its content and closer (`<script>`, `<style>`, `<iframe>`), or an opener or
     * closer alone, to unwrap its element. `$with` takes its place: the separator an unwrapped block leaves (Task 25).
     * False, with nothing removed, when its span doesn't hold the tag.
     */
    public function removeTag(string $with = ''): bool
    {
        $this->room();
        $span = $this->span();
        if (null === $span) {
            return false;
        }
        $tag = (string) $this->get_tag();
        $length = self::removable($this->html, $span->start, $span->length, $tag, $this->is_tag_closer());
        if (null === $length) {
            return false;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($span->start, $length, $with);

        return true;
    }

    /**
     * Removes the token the processor stands on when it is no content: a comment (a bogus one too, `<!x>`,
     * `<![CDATA[x]]>`), a processing instruction (`<?x?>`), a funky comment (`</3>`), `</>` or a doctype, as EmDash's
     * parser drops them; kses would show a comment as escaped text. A bogus comment or processing instruction ends at
     * its first `>`, as in parse5, so what follows a `>` inside one stays. False, with nothing removed, when its span
     * doesn't hold exactly that one whole token.
     *
     * WordPress 6.5 reads a funky comment of one character (`</3>`) up to the next `>`, past its own. Then this removes
     * the comment up to its own `>`, and what follows it, which `unread()` returns, must be read again: the walk ends
     * there, with `readHtml()`.
     */
    public function removeNonContent(): bool
    {
        $type = $this->get_token_type();
        if (! in_array($type, self::NON_CONTENT, true)) {
            return false;
        }
        $this->room();
        $span = $this->span();
        if (null === $span || $span->start < 0 || $span->length <= 0) {
            return false;
        }
        $start = $span->start;
        $length = $span->length;
        if ($start + $length > strlen($this->html)) {
            return false;
        }
        if ('>' !== $this->html[$start + $length - 1] && '>' === ($this->html[$start + $length] ?? '')) {
            // WordPress 6.5 may end a token's span before its `>`.
            $length++;
        }
        $end = strpos($this->html, '>', $start + 2);
        if (
            '#funky-comment' === $type && '</' === substr($this->html, $start, 2) && false !== $end
            && $end < $start + $length - 1
        ) {
            $this->unread = substr($this->html, $end + 1);
            $this->lexical_updates[] = new WP_HTML_Text_Replacement($start, $end + 1 - $start, '');

            return true;
        }
        $check = new WP_HTML_Tag_Processor(substr($this->html, $start, $length));
        $tokens = 0;
        $same = false;
        while ($check->next_token()) {
            if (++$tokens > 1) {
                return false;
            }
            $same = $check->get_token_type() === $type;
        }
        if (! $same || $check->paused_at_incomplete_token()) {
            return false;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($start, $length, '');

        return true;
    }

    /**
     * The HTML after the funky comment `removeNonContent()` last removed, when WordPress read the comment past its `>`
     * (6.5), to be read again. Null otherwise.
     */
    public function unread(): ?string
    {
        return $this->unread;
    }

    /** The updated HTML up to what `unread()` returns: all of it when nothing is unread. */
    public function readHtml(): string
    {
        $html = $this->get_updated_html();

        return null === $this->unread ? $html : substr($html, 0, strlen($html) - strlen($this->unread));
    }

    /**
     * Inserts `$html` just before the tag the processor stands on, in the HTML `get_updated_html()` returns (a
     * `<summary>` left empty gets core's default text before its closer; fix round 1, I1).
     */
    public function insertBefore(string $html): bool
    {
        $this->room();
        $span = $this->span();
        if (null === $span) {
            return false;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($span->start, 0, $html);

        return true;
    }

    /**
     * Removes the `<img>` the processor stands on; when that can't be done, its sources (`IMAGE_SOURCES`), so no remote
     * URL stays. True when the whole tag went.
     */
    public function removeImage(): bool
    {
        if ($this->removeTag()) {
            return true;
        }
        foreach (self::IMAGE_SOURCES as $name) {
            $this->remove_attribute($name);
        }

        return false;
    }

    /**
     * Removes the element whose opener the processor stands on with everything inside it, up to its closer, or to the
     * end of the HTML when it has none. `$nested` counts the openers of the same name inside it (`<template>` in a
     * `<template>`); without it, the first closer ends it. The processor is left on the closer. False, with nothing
     * removed, when the opener's or the closer's span doesn't hold it.
     */
    public function removeElement(bool $nested): bool
    {
        $name = (string) $this->get_tag();
        $foreign = in_array($name, ['SVG', 'MATH'], true);
        if ($foreign && $this->has_self_closing_flag()) {
            // `<svg/>` is empty: the flag ends it in foreign content (in HTML, the browser ignores it).
            return $this->removeTag();
        }
        $this->room();
        $open = $this->span();
        if (null === $open || null === self::removable($this->html, $open->start, $open->length, $name)) {
            return false;
        }
        $depth = 1;
        $end = strlen($this->html);
        while ($this->next_tag(['tag_closers' => 'visit'])) {
            if ($this->get_tag() !== $name) {
                continue;
            }
            if (! $this->is_tag_closer()) {
                $depth += $nested && ! ($foreign && $this->has_self_closing_flag()) ? 1 : 0;
                continue;
            }
            if (--$depth > 0) {
                continue;
            }
            $close = $this->span();
            $length = null === $close ? null : self::removable($this->html, $close->start, $close->length, $name, true);
            if (null === $close || null === $length) {
                return false;
            }
            $end = $close->start + $length;
            break;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($open->start, $end - $open->start, '');

        return true;
    }

    /**
     * The source of the token the processor stands on, as written (a text node keeps its character references), or
     * null when WordPress gives no span for it.
     */
    public function token(): ?string
    {
        $span = $this->span();
        if (null === $span || $span->start < 0 || $span->start + $span->length > strlen($this->html)) {
            return null;
        }

        return substr($this->html, $span->start, $span->length);
    }

    /**
     * Replaces the text node the processor stands on with `$html`, in the HTML `get_updated_html()` returns. False,
     * with nothing changed, when it isn't a text node or its span doesn't read as one.
     */
    public function replaceToken(string $html): bool
    {
        if ('#text' !== $this->get_token_type()) {
            return false;
        }
        $this->room();
        $span = $this->span();
        $text = null === $span ? null : $this->token();
        if (null === $span || null === $text || '' === $text) {
            return false;
        }
        $check = new WP_HTML_Tag_Processor($text);
        $tokens = 0;
        while ($check->next_token()) {
            if ('#text' !== $check->get_token_type()) {
                return false;
            }
            ++$tokens;
        }
        // A lone `<` reads as an unfinished tag on its own, though it was text where it stood (fix round 2, N1).
        if (1 !== $tokens && ! (0 === $tokens && '<' === $text)) {
            return false;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($span->start, $span->length, $html);

        return true;
    }

    /**
     * Once the walk has stopped at an unfinished token (`paused_at_incomplete_token()`), the HTML with everything from
     * that token to its end cut, as parse5 reads an unclosed raw-text element, comment or tag to the end of the input
     * (Task 12 re-review N11), and the tag name of that token, upper case ('' for another token). Null when the token's
     * start can't be read: WordPress keeps it in a private property of its own class.
     *
     * WordPress 6.5 also stops at a funky comment of one character (`</3>`) with no `>` after its own: then only the
     * comment is cut, and `unread` holds what follows it, to be read again (null otherwise).
     *
     * @return array{html: string, tag: string, unread: ?string}|null
     */
    public function cutIncomplete(): ?array
    {
        if (! $this->paused_at_incomplete_token()) {
            return null;
        }
        try {
            $start = (new ReflectionProperty(WP_HTML_Tag_Processor::class, 'bytes_already_parsed'))->getValue($this);
        } catch (ReflectionException) {
            return null;
        }
        $length = strlen($this->html);
        if (! is_int($start) || $start < 0 || $start >= $length || '<' !== $this->html[$start]) {
            return null;
        }
        $tail = substr($this->html, $start);
        $tag = 1 === preg_match('/^<([a-z][^\s\/>]*)/i', $tail, $m) ? strtoupper($m[1]) : '';
        $unread = 1 === preg_match('~^</[^a-zA-Z>]>~', $tail) ? substr($tail, 4) : null;
        foreach ($this->lexical_updates as $update) {
            if (
                $update instanceof WP_HTML_Text_Replacement && $update->start <= $start
                && $update->start + $update->length >= $length
            ) {
                // A removal queued before it already runs to the end (an unclosed `<form>`; fix round 1, M4).
                return ['html' => $this->get_updated_html(), 'tag' => $tag, 'unread' => null];
            }
        }
        // The other edits queued so far are all before the unfinished token, so its text ends the updated HTML.
        $html = $this->get_updated_html();
        if (! str_ends_with($html, $tail)) {
            return null;
        }

        return ['html' => substr($html, 0, strlen($html) - strlen($tail)), 'tag' => $tag, 'unread' => $unread];
    }

    /**
     * The attribute's text, trimmed: empty when it is missing or has no value.
     */
    public function text(string $name): string
    {
        $value = $this->get_attribute($name);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * How many bytes from `$start` to remove for the tag `$tag` (an opener, or with `$closer` a closer) whose span is
     * `$start` and `$length`, or null when they don't hold exactly that one tag: WordPress 6.5 ends a tag's span before
     * its `>`, later versions after it, and the text must read as that tag and nothing more.
     */
    public static function removable(string $html, int $start, int $length, string $tag, bool $closer = false): ?int
    {
        if ($start < 0 || $length <= 0 || $start + $length > strlen($html)) {
            return null;
        }
        $end = $start + $length;
        if ('>' !== $html[$end - 1] && '>' === ($html[$end] ?? '')) {
            $length++;
        }
        $check = new WP_HTML_Tag_Processor(substr($html, $start, $length));
        $tokens = 0;
        $matches = false;
        while ($check->next_token()) {
            if (++$tokens > 1) {
                return null;
            }
            $matches = '#tag' === $check->get_token_type() && $check->get_tag() === strtoupper($tag)
                && $check->is_tag_closer() === $closer;
        }
        if (! $matches || $check->paused_at_incomplete_token()) {
            return null;
        }

        return $length;
    }

    /**
     * Applies the queued edits while the token the processor stands on is whole, once `FLUSH_AT` wait: core applies
     * them itself past 1,000, on its way to the next token, and when the token it stood on was removed it then skips
     * the next one (Task 12 re-review N10).
     */
    private function room(): void
    {
        if (count($this->lexical_updates) >= self::FLUSH_AT) {
            $this->get_updated_html();
        }
    }

    /**
     * The span WordPress bookmarks for the token the processor stands on.
     */
    private function span(): ?WP_HTML_Span
    {
        if (! $this->set_bookmark(self::BOOKMARK)) {
            return null;
        }
        $span = $this->bookmarks[self::BOOKMARK] ?? null;
        $this->release_bookmark(self::BOOKMARK);

        return $span instanceof WP_HTML_Span && is_int($span->start) && is_int($span->length) ? $span : null;
    }
}
