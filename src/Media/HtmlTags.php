<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use WP_HTML_Tag_Processor;
use WP_HTML_Text_Replacement;

/**
 * WordPress's HTML API (`WP_HTML_Tag_Processor`) for the importer's own rewrites of `<a>` and `<img>` (parity slice
 * 9, fix round 1, I1 and M1): it reads and writes attributes as the browser parses them, and adds what the API leaves
 * out, removing the tag it stands on. Only a void element (`<img>`) is removed this way: it has no closing tag.
 */
final class HtmlTags extends WP_HTML_Tag_Processor
{
    private const BOOKMARK = 'flux-importer-remove';

    /**
     * Removes the tag the processor stands on, from the HTML `get_updated_html()` returns.
     */
    public function removeTag(): bool
    {
        if (! $this->set_bookmark(self::BOOKMARK)) {
            return false;
        }
        $span = $this->bookmarks[self::BOOKMARK];
        $length = $span->length;
        // WordPress 6.5 ends a tag's span before its closing `>`; later versions include it.
        $end = $span->start + $length;
        if (substr($this->html, $end - 1, 1) !== '>' && substr($this->html, $end, 1) === '>') {
            $length++;
        }
        $this->lexical_updates[] = new WP_HTML_Text_Replacement($span->start, $length, '');
        $this->release_bookmark(self::BOOKMARK);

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
}
