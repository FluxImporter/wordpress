<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use WP_HTML_Span;
use WP_HTML_Tag_Processor;
use WP_HTML_Text_Replacement;

/**
 * WordPress's HTML API (`WP_HTML_Tag_Processor`) for the importer's own rewrites (parity slice 9, fix round 1, I1 and
 * M1; fix round 2, N2 and N3): it reads and writes attributes as the browser parses them, and adds what the API leaves
 * out, removing what it stands on. As core's own `remove_token()` subclass does, it reads the bookmark's span and adds
 * a text replacement; a span is removed only when it holds the whole tag (`removable()`), so a change in WordPress's
 * internals fails safe. Read the HTML back (`get_updated_html()`) only once the walk is done: WordPress 6.5 can't
 * re-parse from a token that was removed.
 */
final class HtmlTags extends WP_HTML_Tag_Processor
{
    /** The attributes an image's source can come from: what `removeImage()` takes away when it can't remove it. */
    public const IMAGE_SOURCES = ['src', 'srcset', 'data-src', 'data-lazy-src', 'data-srcset', 'data-lazy-srcset'];

    private const BOOKMARK = 'flux-importer-remove';

    /**
     * Removes the tag the processor stands on, from the HTML `get_updated_html()` returns: a void element (`<img>`),
     * or one the processor reads whole with its content and closer (`<script>`, `<style>`, `<iframe>`). False, with
     * nothing removed, when its span doesn't hold the tag.
     */
    public function removeTag(): bool
    {
        $span = $this->span();
        if (null === $span) {
            return false;
        }
        $length = self::removable($this->html, $span->start, $span->length, (string) $this->get_tag());
        if (null === $length) {
            return false;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($span->start, $length, '');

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
