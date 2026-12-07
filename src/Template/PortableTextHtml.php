<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use Closure;
use FluxImporter\Media\HtmlTags;
use FluxImporter\Media\MediaError;
use FluxImporter\Media\MediaUrl;
use FluxImporter\Vendor\League\CommonMark\CommonMarkConverter;
use Throwable;

/**
 * A `portableText` mapping on WordPress (template-format.md D2, spec S8): WordPress stores no Portable Text, so the
 * source becomes sanitised HTML. HTML is sanitised as it is, Markdown is rendered first, and text becomes escaped
 * paragraphs. Markup the sanitiser removes is reported with EmDash's codes (`removed_markup`, or `unknown_markup`
 * with `unknownMarkup: "fail"`), and EmDash's source limits apply.
 *
 * `allowedTags` (Task 25, template-format.md §5) narrows what stays: a tag outside the list is unwrapped before
 * anything else reads the HTML, its text kept, and the sanitiser gets the narrowed list (`narrowedTags()`).
 *
 * @phpstan-type Issue array{code: string, message: string}
 * @phpstan-type Open array{tag: string, kept: bool, pre: bool}
 */
final class PortableTextHtml
{
    public const MAX_SOURCE_BYTES = 512 * 1024;

    public const MAX_MARKDOWN_SOURCE_BYTES = 128 * 1024;

    public const MAX_RECORD_SOURCE_BYTES = 512 * 1024;

    public const MAX_RENDERED_MARKDOWN_BYTES = 2 * 1024 * 1024;

    public const MAX_RECORD_BYTES = 1024 * 1024;

    public const RECORD_SOURCE_TOO_LARGE_MESSAGE =
        'The record\'s Portable Text sources are larger than 512 KiB together';

    public const RECORD_TOO_LARGE_MESSAGE = 'The record\'s Portable Text is larger than 1 MiB';

    /** Removed tags and attributes named in one message. */
    private const LISTED = 10;

    /** Invalid image URLs named one by one (EmDash's `MAX_MARKUP_ISSUES`); the rest are counted. */
    private const MAX_IMAGE_ISSUES = 10;

    /** Alt text inside HTML is cut to this many characters (EmDash's `MAX_ALT_LENGTH`). */
    public const MAX_ALT_LENGTH = 1000;

    /**
     * Active content, removed with everything inside it before anything else reads the HTML (EmDash's `REMOVED`;
     * fix round 2, N2): by tag name, whether an opener of the same name inside it nests (`<template>` in a
     * `<template>`) rather than being ignored or closing it (`<form>`, `<button>`). The processor reads a raw-text
     * element (`<script>`, `<style>`, `<iframe>`) whole, and a void one (`<embed>`, `<input>`) has no content.
     */
    private const REMOVED = [
        'SCRIPT' => false, 'STYLE' => false, 'NOSCRIPT' => true, 'TEMPLATE' => true, 'IFRAME' => false,
        'FRAME' => false, 'OBJECT' => true, 'EMBED' => false, 'VIDEO' => true, 'AUDIO' => true, 'CANVAS' => true,
        'SVG' => true, 'MATH' => true, 'FORM' => false, 'INPUT' => false, 'BUTTON' => false, 'SELECT' => false,
        'TEXTAREA' => false, 'LINK' => false, 'META' => false, 'BASE' => false, 'NOEMBED' => false,
        'NOFRAMES' => false, 'XMP' => false, 'PLAINTEXT' => false, 'TITLE' => false,
    ];

    /** Elements the processor reads whole, with their content and closer, or that have none. */
    private const WHOLE = [
        'SCRIPT', 'STYLE', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP', 'TEXTAREA', 'TITLE', 'FRAME', 'EMBED', 'INPUT',
        'LINK', 'META', 'BASE',
    ];

    /** The tags `allowedTags` may list (template-format.md §5), in the contract's order. */
    public const ALLOWED_TAG_SET = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'a', 'ul', 'ol', 'li', 'blockquote', 'h2', 'h3', 'h4', 'h5',
        'h6', 'code', 'pre', 'hr', 'img',
    ];

    /**
     * Elements that leave one space where they ended when `allowedTags` unwraps them, so words never join: every
     * block-level or line-breaking element EmDash's converter knows (EmDash's `SPACED_WHEN_UNWRAPPED`, Ruling 40).
     */
    private const SPACED = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside',
        'nav', 'address', 'figure', 'figcaption', 'center', 'html', 'body', 'tr', 'dt', 'dd', 'caption', 'summary',
        'legend', 'table', 'thead', 'tbody', 'tfoot', 'colgroup', 'dl', 'details', 'fieldset', 'hgroup', 'menu',
        'dialog', 'search', 'br', 'hr', 'li', 'ul', 'ol', 'blockquote', 'pre', 'td', 'th',
    ];

    /**
     * EmDash's `MAX_PORTABLE_TEXT_NESTING`: more open elements fail the field, with or without `allowedTags`
     * (template-format.md §5 "Nesting"; fix round 1, I2; Ruling 46).
     */
    private const MAX_NESTING = 256;

    /** Elements with no content or closer. */
    private const VOID = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'keygen', 'link', 'meta', 'param', 'source',
        'track', 'wbr',
    ];

    /**
     * Elements whose content the parser reads as text (`noscript` with scripting on), which the processor reads
     * whole but `noscript`.
     */
    private const RAW_TEXT = [
        'script', 'style', 'iframe', 'noembed', 'noframes', 'xmp', 'textarea', 'title', 'noscript',
    ];

    /** Openers that end an open `p`, as the HTML parser does. */
    private const CLOSES_P = [
        'address', 'article', 'aside', 'blockquote', 'center', 'details', 'dialog', 'dir', 'div', 'dl', 'fieldset',
        'figcaption', 'figure', 'footer', 'header', 'hgroup', 'main', 'menu', 'nav', 'ol', 'p', 'search', 'section',
        'summary', 'ul', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'listing', 'table', 'hr', 'xmp', 'li', 'dd', 'dt',
    ];

    /** Elements past which an open `p`, `li`, `dd` or `dt` isn't ended by a new opener. */
    private const SCOPE = [
        'table', 'td', 'th', 'caption', 'button', 'template', 'object', 'marquee', 'applet', 'ul', 'ol', 'dl',
        'blockquote', 'section', 'article', 'aside', 'nav', 'header', 'footer', 'main', 'figure', 'details',
        'fieldset', 'pre',
    ];

    /** @var Closure(string, ?list<string>): string */
    private readonly Closure $sanitize;

    /**
     * @param (Closure(string, ?list<string>): string)|null $sanitize The HTML sanitiser, given the `allowedTags` list
     *     (null without one): `wp_kses_post` by default, or `wp_kses` with the narrowed list (`narrowedTags()`).
     */
    public function __construct(?Closure $sanitize = null)
    {
        $this->sanitize = $sanitize ?? static fn (string $html, ?array $tags = null): string => null === $tags
            ? wp_kses_post($html)
            : wp_kses($html, self::narrowedTags(wp_kses_allowed_html('post'), array_values($tags)));
    }

    /**
     * The sanitiser's tags narrowed to `allowedTags`: the tags both lists hold, each with the sanitiser's attributes,
     * so the option never widens what `wp_kses_post` allows.
     *
     * @param  array<string, mixed> $post The sanitiser's tags, by name, with their attributes.
     * @param  list<string>         $tags
     * @return array<string, mixed>
     */
    public static function narrowedTags(array $post, array $tags): array
    {
        return array_intersect_key($post, array_flip($tags));
    }

    /**
     * Why one field's source text is too large to convert, or null (`portableTextSourceProblem`).
     *
     * @return array{code: string, message: string}|null
     */
    public static function sourceProblem(string $text, string $format): ?array
    {
        if ('markdown' === $format) {
            return strlen($text) > self::MAX_MARKDOWN_SOURCE_BYTES
                ? ['code' => 'portable_text_too_large', 'message' => 'The Markdown is larger than 128 KiB']
                : null;
        }

        return strlen($text) > self::MAX_SOURCE_BYTES
            ? ['code' => 'portable_text_too_large', 'message' => 'The text is larger than 512 KiB']
            : null;
    }

    /**
     * Converts one source value. HTML that leaves nothing once sanitised is empty (`html` null), as markup that
     * leaves no block is in EmDash.
     *
     * @param  array<string, mixed> $options The mapping: `format`, `unknownMarkup`, `allowedTags`, `baseUrl`, `images`,
     *     `imageErrors`.
     * @return array{html: ?string, errors: list<Issue>, warnings: list<Issue>}
     */
    public function convert(string $text, array $options): array
    {
        $format = (string) ($options['format'] ?? 'html');
        $problem = self::sourceProblem($text, $format);
        if (null !== $problem) {
            return ['html' => null, 'errors' => [$problem], 'warnings' => []];
        }
        if ('text' === $format) {
            return ['html' => self::paragraphs($text), 'errors' => [], 'warnings' => []];
        }
        $html = $text;
        if ('markdown' === $format) {
            try {
                $html = (new CommonMarkConverter(['html_input' => 'allow', 'allow_unsafe_links' => false]))
                    ->convert($text)->getContent();
            } catch (Throwable $e) {
                return ['html' => null, 'errors' => [[
                    'code' => 'portable_text_failed',
                    'message' => 'The Markdown could not be converted: ' . $e->getMessage(),
                ]], 'warnings' => []];
            }
            if (strlen($html) > self::MAX_RENDERED_MARKDOWN_BYTES) {
                return ['html' => null, 'errors' => [[
                    'code' => 'portable_text_too_large',
                    'message' => 'The Markdown renders to more than 2 MiB of HTML',
                ]], 'warnings' => []];
            }
        }
        // Active content goes first, with what is inside it: a lazy image's `<noscript>` fallback, an image in a
        // `<script>` (fix round 2, N2).
        $stripped = self::strip($html);
        if (null === $stripped) {
            return ['html' => null, 'errors' => [[
                'code' => 'portable_text_failed',
                'message' => 'The HTML could not be converted: WordPress\'s HTML API could not remove active content',
            ]], 'warnings' => []];
        }
        $allowed = is_array($options['allowedTags'] ?? null)
            ? array_values(array_unique(array_map('strval', $options['allowedTags'])))
            : null;
        // EmDash's parser counts open elements as it reads, before anything is removed (Ruling 46). With `allowedTags`
        // and nothing removed, `unwrap()` counts the same elements on the same HTML, so it isn't read twice: it walks
        // the whole field, or skips it only when `mayNestTooDeep()` says it can't nest past the limit.
        if ((null === $allowed || $stripped['html'] !== $html) && self::nestsTooDeep($html)) {
            return ['html' => null, 'errors' => [self::tooComplex()], 'warnings' => []];
        }
        $unwrapped = 0;
        if (null !== $allowed) {
            // Then every tag outside the list, before an image or link outside it is read (EmDash's `unwrapTags`).
            $narrowed = self::unwrap($stripped['html'], $allowed);
            if (null === $narrowed) {
                return ['html' => null, 'errors' => [[
                    'code' => 'portable_text_failed',
                    'message' => 'The HTML could not be converted: WordPress\'s HTML API could not unwrap a tag',
                ]], 'warnings' => []];
            }
            if (isset($narrowed['error'])) {
                return ['html' => null, 'errors' => [$narrowed['error']], 'warnings' => []];
            }
            $stripped['html'] = $narrowed['html'];
            $unwrapped = $narrowed['unwrapped'];
        }
        // Each image's source and each link's address are settled on the HTML as written, before the sanitiser drops
        // what it doesn't allow (a `data:` placeholder, `srcset`), so a lazy image keeps its real source (fix round 1,
        // I1).
        $addressed = self::addresses($stripped['html'], $options);
        if ([] !== $addressed['errors']) {
            return ['html' => null, 'errors' => $addressed['errors'], 'warnings' => $addressed['warnings']];
        }
        $html = $addressed['html'];
        $sanitized = ($this->sanitize)($html, $allowed);
        $clean = self::unread($sanitized, $addressed['images'], $addressed['warnings']);
        if (null !== $allowed) {
            $issue = self::narrowedIssue($unwrapped, $stripped['count'], self::removed($html, $sanitized), $options);
            if (null !== $issue && 'unknown_markup' === $issue['code']) {
                return ['html' => null, 'errors' => [$issue], 'warnings' => []];
            }
            $warnings = array_merge(null === $issue ? [] : [$issue], $addressed['warnings']);

            return ['html' => '' === trim($clean) ? null : $clean, 'errors' => [], 'warnings' => $warnings];
        }
        $removed = array_values(array_unique([...$stripped['removed'], ...self::removed($html, $sanitized)]));
        $warnings = [];
        if ([] !== $removed) {
            $shown = array_slice($removed, 0, self::LISTED);
            $more = count($removed) - count($shown);
            $issue = 'fail' === ($options['unknownMarkup'] ?? 'warn')
                ? ['code' => 'unknown_markup', 'message' => 'Markup WordPress does not allow: ']
                : ['code' => 'removed_markup', 'message' => 'Removed markup WordPress does not allow: '];
            $issue['message'] .= implode(', ', $shown) . ($more > 0 ? sprintf(' and %d more', $more) : '');
            if ('unknown_markup' === $issue['code']) {
                return ['html' => null, 'errors' => [$issue], 'warnings' => []];
            }
            $warnings[] = $issue;
        }
        $warnings = array_merge($warnings, $addressed['warnings']);

        return ['html' => '' === trim($clean) ? null : $clean, 'errors' => [], 'warnings' => $warnings];
    }

    /**
     * Links and images against the mapping's `baseUrl` (parity slice 9, spec I14, I15; EmDash's `safeHref` and the
     * walker's `image()`), on the HTML before it is sanitised, read with WordPress's HTML API: a relative link
     * resolves, or without a base keeps its text and loses its address (`link_dropped`); `images: "skip"` leaves every
     * image out. An image's source is its `src`, else (for an empty or `data:` one) `data-src` or `data-lazy-src`,
     * else the widest candidate of `srcset` (or `data-srcset`, `data-lazy-srcset`); it is resolved and normalized for
     * the URL map, the image's other sources go, and alt is cut to 1,000 characters (`alt_truncated`). An image whose
     * source can't be used is left out (`image_dropped`) or, with `imageErrors: "fail"`, fails `invalid_media_url`.
     *
     * Also returns each image source it wrote, for `unread()`.
     *
     * @param  array<string, mixed> $options
     * @return array{html: string, errors: list<Issue>, warnings: list<Issue>, images: array<string, true>}
     */
    private static function addresses(string $html, array $options): array
    {
        if (false === stripos($html, '<a') && false === stripos($html, '<img')) {
            return ['html' => $html, 'errors' => [], 'warnings' => [], 'images' => []];
        }
        $base = is_string($options['baseUrl'] ?? null) ? $options['baseUrl'] : null;
        $skip = 'skip' === ($options['images'] ?? 'import');
        $dropped = 0;
        $invalid = [];
        $cut = 0;
        $images = [];
        $kept = 0;
        $tags = new HtmlTags($html);
        while ($tags->next_tag()) {
            $tag = $tags->get_tag();
            if ('A' === $tag) {
                $href = $tags->text('href');
                if ('' === $href || str_starts_with($href, '#') || MediaUrl::hasScheme($href)) {
                    continue;
                }
                $resolved = MediaUrl::resolve($href, $base);
                if (null === $resolved) {
                    ++$dropped;
                    $tags->remove_attribute('href');
                } else {
                    $tags->set_attribute('href', $resolved);
                }
                continue;
            }
            if ('IMG' !== $tag) {
                continue;
            }
            $raw = $skip ? '' : self::imageSource($tags);
            if ('' === $raw) {
                $kept += $tags->removeImage() ? 0 : 1;
                continue;
            }
            $absolute = MediaUrl::resolve($raw, $base);
            $url = null;
            $problem = 'A relative URL needs the mapping\'s baseUrl';
            if (null !== $absolute) {
                try {
                    $url = MediaUrl::normalize($absolute);
                } catch (MediaError $e) {
                    $problem = $e->getMessage();
                }
            }
            if (null === $url) {
                $invalid[] = self::shownUrl($raw) . ': ' . $problem;
                $kept += $tags->removeImage() ? 0 : 1;
                continue;
            }
            // The image is the attachment the URL becomes: the remote file's other sources go.
            $tags->set_attribute('src', $url);
            foreach (['srcset', 'sizes', 'data-src', 'data-lazy-src', 'data-srcset', 'data-lazy-srcset'] as $name) {
                $tags->remove_attribute($name);
            }
            $images[$url] = true;
            $alt = $tags->get_attribute('alt');
            if (is_string($alt)) {
                $alt = trim($alt);
                if (mb_strlen($alt) > self::MAX_ALT_LENGTH) {
                    $alt = mb_substr($alt, 0, self::MAX_ALT_LENGTH);
                    ++$cut;
                }
                $tags->set_attribute('alt', $alt);
            }
        }
        $html = $tags->get_updated_html();
        $warnings = [];
        if ($kept > 0) {
            $warnings[] = self::unremoved($kept);
        }
        if ($dropped > 0) {
            $warnings[] = ['code' => 'link_dropped', 'message' => sprintf(
                'Kept the text of %s without the address: a relative address needs the mapping\'s baseUrl',
                self::plural($dropped, 'link'),
            )];
        }
        if ($cut > 0) {
            $warnings[] = ['code' => 'alt_truncated', 'message' => sprintf(
                'Cut the alt text of %s to %d characters',
                self::plural($cut, 'image'),
                self::MAX_ALT_LENGTH,
            )];
        }
        $fail = 'fail' === ($options['imageErrors'] ?? 'drop');
        $issues = [];
        foreach (array_slice($invalid, 0, self::MAX_IMAGE_ISSUES) as $message) {
            $issues[] = $fail
                ? ['code' => 'invalid_media_url', 'message' => $message]
                : ['code' => 'image_dropped', 'message' => 'invalid_media_url: ' . $message];
        }
        $more = count($invalid) - self::MAX_IMAGE_ISSUES;
        if ($more > 0) {
            $message = self::plural($more, 'more image') . ' with an invalid URL';
            $issues[] = $fail
                ? ['code' => 'invalid_media_url', 'message' => $message]
                : ['code' => 'image_dropped', 'message' => 'invalid_media_url: ' . $message];
        }

        return $fail
            ? ['html' => $html, 'errors' => $issues, 'warnings' => $warnings, 'images' => $images]
            : ['html' => $html, 'errors' => [], 'warnings' => array_merge($warnings, $issues), 'images' => $images];
    }

    /**
     * Removes the active elements (`REMOVED`) with what is inside them, read with WordPress's HTML API, drops comments
     * and the other tokens that are no content (`HtmlTags::removeNonContent()`, as EmDash's parser does; kses would
     * show a comment as escaped text), and cuts the HTML at an unfinished token. Returns the HTML, the tags removed
     * (`<script>`) and how many elements went, or null when the API couldn't remove an element or read where the
     * unfinished token starts. A comment is neither: it counts as nothing removed.
     *
     * @return array{html: string, removed: list<string>, count: int}|null
     */
    private static function strip(string $html): ?array
    {
        $removed = [];
        // `<!` starts a comment, CDATA or a doctype, `<?` a processing instruction (a bogus comment before WordPress
        // 7.1); `</` before anything but a letter, a funky comment or `</>`.
        $found = 1 === preg_match('~<[!?]|</[^a-zA-Z]~', $html);
        foreach ($found ? [] : array_keys(self::REMOVED) as $name) {
            if (false !== stripos($html, '<' . $name)) {
                $found = true;
                break;
            }
        }
        if (! $found) {
            return ['html' => $html, 'removed' => [], 'count' => 0];
        }
        $done = '';
        $tags = new HtmlTags($html);
        while (true) {
            while ($tags->next_token()) {
                if ('#tag' !== $tags->get_token_type()) {
                    // Nothing found on WordPress 6.5 to 7.1 makes this false, but if it is: kses keeps a whole comment
                    // as a comment and drops any other `<...>` that isn't a tag, so only an unfinished comment would
                    // show as escaped text.
                    $tags->removeNonContent();
                    $unread = $tags->unread();
                    if (null !== $unread) {
                        // WordPress 6.5 read a funky comment past its `>`: read what follows it again, from there.
                        $done .= $tags->readHtml();
                        $tags = new HtmlTags($unread);
                    }
                    continue;
                }
                if ($tags->is_tag_closer()) {
                    continue;
                }
                $name = (string) $tags->get_tag();
                if (! isset(self::REMOVED[$name])) {
                    continue;
                }
                $gone = in_array($name, self::WHOLE, true)
                    ? $tags->removeTag()
                    : $tags->removeElement(self::REMOVED[$name]);
                if (! $gone) {
                    return null;
                }
                $removed[] = '<' . strtolower($name) . '>';
            }
            if (! $tags->paused_at_incomplete_token()) {
                break;
            }
            // An unclosed raw-text element (`<style>` with no `</style>`), comment or tag runs to the end of the input,
            // as parse5 reads it: nothing after it reaches the sanitiser (Task 12 re-review N11).
            $cut = $tags->cutIncomplete();
            if (null === $cut) {
                return null;
            }
            if (null !== $cut['unread']) {
                // WordPress 6.5 found no `>` after a funky comment's own: only the comment goes.
                $done .= $cut['html'];
                $tags = new HtmlTags($cut['unread']);
                continue;
            }
            if (isset(self::REMOVED[$cut['tag']])) {
                $removed[] = '<' . strtolower($cut['tag']) . '>';
            }
            return [
                'html' => $done . $cut['html'],
                'removed' => array_values(array_unique($removed)),
                'count' => count($removed),
            ];
        }

        return [
            'html' => $done . $tags->get_updated_html(),
            'removed' => array_values(array_unique($removed)),
            'count' => count($removed),
        ];
    }

    /**
     * The field's one warning under `allowedTags` (EmDash's wording, which counts the elements unwrapped and the active
     * content removed), followed by the markup the sanitiser removed besides; `unknown_markup` with
     * `unknownMarkup: "fail"`. Null when nothing went.
     *
     * @param  list<string>         $sanitised What the sanitiser removed (`removed()`).
     * @param  array<string, mixed> $options
     * @return Issue|null
     */
    private static function narrowedIssue(int $unwrapped, int $removed, array $sanitised, array $options): ?array
    {
        $parts = [];
        if ($unwrapped > 0) {
            $parts[] = sprintf('Kept the text of %s outside allowedTags', self::plural($unwrapped, 'element'));
        }
        if ($removed > 0) {
            $parts[] = sprintf('removed %s of active content with its text', self::plural($removed, 'element'));
        }
        if ([] !== $sanitised) {
            $shown = array_slice($sanitised, 0, self::LISTED);
            $more = count($sanitised) - count($shown);
            $parts[] = 'removed markup WordPress does not allow: ' . implode(', ', $shown)
                . ($more > 0 ? sprintf(' and %d more', $more) : '');
        }
        if ([] === $parts) {
            return null;
        }
        $message = implode('; ', $parts);

        return [
            'code' => 'fail' === ($options['unknownMarkup'] ?? 'warn') ? 'unknown_markup' : 'removed_markup',
            'message' => ucfirst($message),
        ];
    }

    /**
     * Applies `allowedTags` (template-format.md §5; EmDash's `unwrapTags`, Ruling 40), read with WordPress's HTML API:
     * each element whose tag isn't listed loses its opener and closer and keeps its content. One that is block-level
     * or line-breaking (`SPACED`) leaves a space where it ended, so words don't join; inside a kept `pre` nothing is
     * added except for a `br`, which leaves the newline the `pre` would have given it (two when it comes first, as the
     * parser drops a newline straight after `<pre>`). Active content is already gone (`strip()`).
     *
     * Elements end where the HTML parser ends them, as EmDash's `parse5` does for the common cases: at their closer,
     * at the opener that ends an open `p`, `li`, `dd`, `dt` or heading, at a closer of an element around them, or at
     * the end; a `tr` or cell written straight in a `table` gets the `tbody` (and `tr`) the parser adds. A kept element
     * that ends anywhere but at its own closer gets one there (fix round 1, I1), so the unwrapped text after it stays
     * outside it. A closer that ends nothing goes, as the parser ignores it; after the first opener `</p>` is an empty
     * paragraph and `</br>` a `br`. A raw `<` in text is written `&lt;`, so it can't start a tag once the tag after it
     * is gone (M1). More than `MAX_NESTING` open elements fail the field with EmDash's `portable_text_too_complex`
     * (I2), which also bounds the walk back through open elements that ending one takes.
     *
     * Not reproduced (docs/shared/fixtures/README.md): formatting elements the parser reopens after a misnested closer
     * (the adoption agency algorithm), text or elements it moves out of a table (foster parenting), and a table cell
     * or row outside any table, which parse5's `template` context still reads as one. There the counts in the message
     * or a space may differ from EmDash's; the text is kept.
     *
     * Returns the HTML and how many elements were unwrapped, an `error` when the markup nests too deep, or null when
     * the API couldn't remove a tag or read where an unfinished token starts.
     *
     * @param  list<string> $allowed
     * @return array{html: string, unwrapped: int}|array{error: Issue}|null
     */
    private static function unwrap(string $html, array $allowed): ?array
    {
        $uncommented = (string) preg_replace('/<!--.*?(?:-->|$)/s', '', $html);
        preg_match_all('/<(\/?)([a-zA-Z][^\s\/>]*)/', $uncommented, $names);
        if (
            ! self::mayNestTooDeep($html) && 1 !== preg_match('/<\/br/i', $html)
            && '/' !== ($names[1][0] ?? '') && [] === array_diff(array_map('strtolower', $names[2]), $allowed)
        ) {
            // Nothing to unwrap, too few openers to nest past the limit (fix round 3, I1: `convert()` relies on this
            // count), no closer before the first opener and no `</br>`, which a browser reads as a `p` or `br` where
            // parse5 may ignore them (fix round 2, N2): the browser ends each kept element itself.
            return ['html' => $html, 'unwrapped' => 0];
        }
        $keep = array_flip($allowed);
        $tags = new HtmlTags($html);
        // The open elements, innermost last; `pre` when one is inside a kept `pre`.
        $open = [];
        $count = 0;
        // Whether an opener came yet: parse5 reads a fragment in a `template`, where a closer before any opener is
        // ignored, and after one as in a body, where `</p>` is an empty paragraph and `</br>` a `br`.
        $body = false;
        // Whether nothing was written since a kept `<pre>` opener.
        $preStart = false;
        while ($tags->next_token()) {
            $type = $tags->get_token_type();
            if ('#text' === $type) {
                $source = (string) $tags->token();
                if (str_contains($source, '<') && ! $tags->replaceToken(str_replace('<', '&lt;', $source))) {
                    return null;
                }
                $preStart = $preStart && '' === $source;
                continue;
            }
            if ('#tag' !== $type) {
                continue;
            }
            $tag = strtolower((string) $tags->get_tag());
            $kept = isset($keep[$tag]);
            if (in_array($tag, ['html', 'head', 'body'], true)) {
                // The parser ignores them inside a fragment.
                if (! $kept && ! $tags->removeTag()) {
                    return null;
                }
                continue;
            }
            // Later WordPress versions read `</br>` as a `br` opener themselves; the source says what was written.
            $closer = $tags->is_tag_closer() || str_starts_with((string) $tags->token(), '</');
            if ($closer && 'br' === $tag && $body) {
                $closer = false;
            }
            $body = $body || ! $closer;
            if ($closer) {
                $at = self::lastOpen($open, [$tag]);
                if (null === $at && 'p' === $tag && $body) {
                    // A `</p>` with no `p` open is an empty paragraph.
                    $count += self::push($open, 'p', $kept);
                    $at = count($open) - 1;
                }
                if (null === $at) {
                    // A closer that ends nothing: the parser ignores it, kept or not.
                    if (! $tags->removeTag()) {
                        return null;
                    }
                    continue;
                }
                // The elements inside it end here too, then it does, at its own closer when it is kept.
                $ended = self::end($open, $at + 1) . self::end($open, $at, false);
                $done = $kept
                    ? '' === $ended || $tags->insertBefore($ended)
                    : $tags->removeTag($ended);
                if (! $done) {
                    return null;
                }
                // An unwrapped element that left nothing doesn't end the start of a kept `pre` (fix round 2, N3).
                $preStart = $preStart && ! $kept && '' === $ended;
                continue;
            }
            $ended = self::implied($tag, $open, $keep, $count);
            $opensPre = false;
            if (in_array($tag, self::VOID, true)) {
                if (! $kept) {
                    ++$count;
                    $own = self::inKeptPre($open)
                        ? ('br' === $tag ? "\n" : '')
                        : (in_array($tag, self::SPACED, true) ? ' ' : '');
                    $ended .= $preStart && '' === $ended && "\n" === $own ? "\n\n" : $own;
                }
            } else {
                $count += self::push($open, $tag, $kept);
                $opensPre = $kept && 'pre' === $tag;
            }
            if (count($open) > self::MAX_NESTING) {
                return ['error' => self::tooComplex()];
            }
            $done = $kept
                ? '' === $ended || $tags->insertBefore($ended)
                : $tags->removeTag($ended);
            if (! $done) {
                return null;
            }
            $preStart = $opensPre || ($preStart && ! $kept && '' === $ended);
        }
        if ($tags->paused_at_incomplete_token()) {
            // An unfinished tag or comment at the end gives no element: the parser drops it.
            $cut = $tags->cutIncomplete();
            if (null === $cut) {
                return null;
            }
            $html = $cut['html'];
        } else {
            $html = $tags->get_updated_html();
        }

        return ['html' => $html . self::end($open, 0), 'unwrapped' => $count];
    }

    /**
     * Whether more than `MAX_NESTING` elements are open at once as EmDash's parser reads the HTML (template-format.md
     * §5 "Nesting", Ruling 46), with the open elements `unwrap()` keeps: every element the parser opens, implied
     * `tbody` and `tr` included, until it ends it. A void element, one written self-closing in `svg` or `math`, and
     * text don't count, nor does the content of a raw-text element (`script`, `style`, `textarea`, and `noscript` as
     * read with scripting on), though the element itself does while it is open.
     *
     * A value with few openers is never read (`mayNestTooDeep()`).
     */
    private static function nestsTooDeep(string $html): bool
    {
        if (! self::mayNestTooDeep($html)) {
            return false;
        }
        $tags = new HtmlTags($html);
        $open = [];
        $count = 0;
        $body = false;
        while ($tags->next_tag(['tag_closers' => 'visit'])) {
            $tag = strtolower((string) $tags->get_tag());
            if (in_array($tag, ['html', 'head', 'body'], true)) {
                continue;
            }
            $closer = $tags->is_tag_closer() || str_starts_with((string) $tags->token(), '</');
            if ($closer && 'br' === $tag && $body) {
                $closer = false;
            }
            $body = $body || ! $closer;
            if ($closer) {
                $at = self::lastOpen($open, [$tag]);
                if (null !== $at) {
                    self::end($open, $at);
                }
                continue;
            }
            self::implied($tag, $open, [], $count);
            $foreign = $tags->has_self_closing_flag()
                && (in_array($tag, ['svg', 'math'], true) || null !== self::lastOpen($open, ['svg', 'math']));
            $raw = in_array($tag, self::RAW_TEXT, true);
            $empty = ! $raw && ($foreign || in_array($tag, self::VOID, true));
            if (count($open) + ($empty ? 0 : 1) > self::MAX_NESTING) {
                return true;
            }
            if ('noscript' === $tag) {
                // The processor reads its content as markup; the parser, with scripting on, as text.
                while ($tags->next_tag(['tag_closers' => 'visit'])) {
                    if ('NOSCRIPT' === $tags->get_tag() && $tags->is_tag_closer()) {
                        break;
                    }
                }
            } elseif (! $raw && ! $empty) {
                self::push($open, $tag, false);
            }
        }

        return false;
    }

    /**
     * Whether the HTML has openers enough to nest past `MAX_NESTING`: each opens one element, and a row or cell up to
     * two more (the `tbody` and `tr` the parser adds in a `table`). False means it can't, without reading it.
     */
    private static function mayNestTooDeep(string $html): bool
    {
        preg_match_all('/<([a-zA-Z][^\s\/>]*)/', $html, $openers);
        $rows = count(array_intersect(array_map('strtolower', $openers[1]), ['tr', 'td', 'th']));

        return count($openers[1]) + 2 * $rows > self::MAX_NESTING;
    }

    /**
     * EmDash's error for markup nested past `MAX_NESTING`.
     *
     * @return Issue
     */
    private static function tooComplex(): array
    {
        return [
            'code' => 'portable_text_too_complex',
            'message' => sprintf('The markup nests more than %d elements deep', self::MAX_NESTING),
        ];
    }

    /**
     * Opens an element; 1 when it is unwrapped (counted), else 0.
     *
     * @param list<Open> $open
     */
    private static function push(array &$open, string $tag, bool $kept): int
    {
        $open[] = ['tag' => $tag, 'kept' => $kept, 'pre' => self::inKeptPre($open)];

        return $kept ? 0 : 1;
    }

    /**
     * Whether what comes next is inside a kept `pre`.
     *
     * @param list<Open> $open
     */
    private static function inKeptPre(array $open): bool
    {
        $top = [] === $open ? null : $open[count($open) - 1];

        return null !== $top && ($top['pre'] || ($top['kept'] && 'pre' === $top['tag']));
    }

    /**
     * Ends the open elements from `$from` up, innermost first, and returns what they leave: the closer of each kept
     * element (fix round 1, I1), as the source doesn't end it there, and a space for each unwrapped `SPACED` element
     * outside a kept `pre`. Without `$close`, the outermost one's own closer is being read, so a kept one gets none.
     *
     * @param list<Open> $open
     */
    private static function end(array &$open, int $from, bool $close = true): string
    {
        $left = '';
        for ($n = count($open); $n > $from; --$n) {
            $element = array_pop($open);
            if (null === $element) {
                break;
            }
            if ($element['kept']) {
                $left .= $close || $n - 1 > $from ? '</' . $element['tag'] . '>' : '';
            } elseif (! $element['pre'] && in_array($element['tag'], self::SPACED, true)) {
                $left .= ' ';
            }
        }

        return $left;
    }

    /**
     * Ends the open elements an opener of `$tag` ends, as the HTML parser does, and returns what they leave: the open
     * `li` (for an `li`), `dd` or `dt` (for either), an open `p` (for a block opener), a heading (for a heading), and
     * the table parts a new row, cell or section ends. A row or cell written straight in a `table` or section gets
     * the `tbody` and `tr` the parser adds, counted in `$count` as they are unwrapped.
     *
     * @param list<Open>         $open
     * @param array<string, int> $keep
     */
    private static function implied(string $tag, array &$open, array $keep, int &$count): string
    {
        $left = '';
        if (in_array($tag, ['li', 'dd', 'dt'], true)) {
            $at = self::lastOpen($open, 'li' === $tag ? ['li'] : ['dd', 'dt'], true);
            $left .= null === $at ? '' : self::end($open, $at);
        }
        if (in_array($tag, self::CLOSES_P, true)) {
            $at = self::lastOpen($open, ['p'], true);
            $left .= null === $at ? '' : self::end($open, $at);
        }
        $headings = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
        $n = count($open);
        if (in_array($tag, $headings, true) && $n > 0 && in_array($open[$n - 1]['tag'], $headings, true)) {
            $left .= self::end($open, $n - 1);
        }
        // What each table part goes in: a cell in a row, a row in a section, a section in the table.
        $parents = [
            'td' => ['tr', 'tbody', 'thead', 'tfoot', 'table'],
            'th' => ['tr', 'tbody', 'thead', 'tfoot', 'table'],
            'tr' => ['tbody', 'thead', 'tfoot', 'table'],
            'tbody' => ['table'],
            'thead' => ['table'],
            'tfoot' => ['table'],
        ];
        $table = isset($parents[$tag]) ? self::lastOpen($open, ['table']) : null;
        if (null === $table) {
            return $left;
        }
        $at = max($table, self::lastOpen($open, $parents[$tag]) ?? $table);
        $left .= self::end($open, $at + 1);
        $in = $open[$at]['tag'] ?? 'table';
        if (in_array($tag, ['td', 'th', 'tr'], true) && 'table' === $in) {
            $count += self::push($open, 'tbody', isset($keep['tbody']));
            $in = 'tbody';
        }
        if (in_array($tag, ['td', 'th'], true) && 'tr' !== $in) {
            $count += self::push($open, 'tr', isset($keep['tr']));
        }

        return $left;
    }

    /**
     * The index of the innermost open element named one of `$names`, or null; with `$scoped`, none past a `SCOPE`
     * element (other than one of `$names`).
     *
     * @param list<Open>   $open
     * @param list<string> $names
     */
    private static function lastOpen(array $open, array $names, bool $scoped = false): ?int
    {
        for ($i = count($open) - 1; $i >= 0; --$i) {
            if (in_array($open[$i]['tag'], $names, true)) {
                return $i;
            }
            if ($scoped && in_array($open[$i]['tag'], self::SCOPE, true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The sanitised HTML without any image `addresses()` did not write (`$images`, by source; fix round 2, N2): no
     * image the importer did not read (one in markup the API stopped at, or one the sanitiser left) is ever kept.
     *
     * @param array<string, true> $images
     * @param list<Issue>         $warnings
     */
    private static function unread(string $clean, array $images, array &$warnings): string
    {
        if (false === stripos($clean, '<img')) {
            return $clean;
        }
        $tags = new HtmlTags($clean);
        $left = 0;
        $kept = 0;
        while ($tags->next_tag(['tag_name' => 'img'])) {
            if (isset($images[$tags->text('src')])) {
                continue;
            }
            ++$left;
            $kept += $tags->removeImage() ? 0 : 1;
        }
        if (0 === $left) {
            return $clean;
        }
        $warnings[] = ['code' => 'image_dropped', 'message' => sprintf(
            'Left out %s the importer did not read',
            self::plural($left, 'image'),
        )];
        if ($kept > 0) {
            $warnings[] = self::unremoved($kept);
        }

        return $tags->get_updated_html();
    }

    /**
     * The warning for images whose tag WordPress's HTML API could not remove: their sources were removed instead.
     *
     * @return Issue
     */
    public static function unremoved(int $n): array
    {
        return ['code' => 'image_dropped', 'message' => sprintf(
            'Removed the source of %s: WordPress\'s HTML API could not remove the tag',
            self::plural($n, 'image'),
        )];
    }

    /**
     * The image's source as written: `src`; for an empty or `data:` one, a lazy loader's `data-src` or
     * `data-lazy-src`, else the widest `srcset` candidate; else `src` as it is.
     */
    private static function imageSource(HtmlTags $tags): string
    {
        $src = $tags->text('src');
        if ('' !== $src && 1 !== preg_match('/^data:/i', $src)) {
            return $src;
        }
        foreach (['data-src', 'data-lazy-src'] as $name) {
            $lazy = $tags->text($name);
            if ('' !== $lazy && 1 !== preg_match('/^data:/i', $lazy)) {
                return $lazy;
            }
        }
        foreach (['srcset', 'data-srcset', 'data-lazy-srcset'] as $name) {
            $widest = self::widest($tags->text($name));
            if (null !== $widest) {
                return $widest;
            }
        }

        return $src;
    }

    /**
     * The `srcset` candidate with the largest width (`480w`) or density (`2x`); the first when none says. Candidates
     * are read as the HTML standard reads them: a URL is a run of non-space characters, so it may hold commas
     * (`c_scale,w_480`), less any it ends with; its descriptors run to the next comma.
     */
    private static function widest(string $srcset): ?string
    {
        $best = null;
        $bestSize = -1.0;
        $at = 0;
        $length = strlen($srcset);
        while ($at < $length) {
            $at += strspn($srcset, ", \t\n\r\f", $at);
            if ($at >= $length) {
                break;
            }
            $url = substr($srcset, $at, strcspn($srcset, " \t\n\r\f", $at));
            $at += strlen($url);
            $descriptors = '';
            $trimmed = rtrim($url, ',');
            if ($trimmed === $url) {
                $descriptors = substr($srcset, $at, strcspn($srcset, ',', $at));
                $at += strlen($descriptors) + 1;
            }
            if ('' === $trimmed || 1 === preg_match('/^data:/i', $trimmed)) {
                continue;
            }
            $size = 1 === preg_match('/^\s*(\d+(?:\.\d+)?)[wx]\s*$/i', $descriptors, $m) ? (float) $m[1] : 0.0;
            if ($size > $bestSize) {
                $best = $trimmed;
                $bestSize = $size;
            }
        }

        return $best;
    }

    private static function plural(int $n, string $word): string
    {
        return $n . ' ' . (1 === $n ? $word : $word . 's');
    }

    /**
     * A URL as a message shows it: at most 200 characters (EmDash's `shownUrl`).
     */
    public static function shownUrl(string $url): string
    {
        return mb_strlen($url) > 200 ? mb_substr($url, 0, 199) . '…' : $url;
    }

    /**
     * Plain text as paragraphs: blank lines split them, single line breaks become `<br>`, and the text is escaped.
     */
    private static function paragraphs(string $text): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $out = [];
        foreach (preg_split('/\n[ \t]*\n\s*/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ('' === $paragraph) {
                continue;
            }
            $lines = array_map(
                static fn (string $line): string => htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                explode("\n", $paragraph),
            );
            $out[] = '<p>' . implode('<br>', $lines) . '</p>';
        }

        return [] === $out ? null : implode("\n", $out);
    }

    /**
     * The tags and attributes in `$before` that `$after` lost, in order of first loss, each named once: `<script>`,
     * `onclick on <a>`. Text, whitespace and entities don't count.
     *
     * @return list<string>
     */
    private static function removed(string $before, string $after): array
    {
        $left = self::markup($after);
        $lost = [];
        foreach (self::markup($before) as $item => $count) {
            if (($left[$item] ?? 0) < $count) {
                $lost[] = $item;
            }
        }

        return $lost;
    }

    /**
     * Each opening tag and each attribute of one, counted.
     *
     * @return array<string, int>
     */
    private static function markup(string $html): array
    {
        $counts = [];
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        preg_match_all('/<([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $html, $tags, PREG_SET_ORDER);
        foreach ($tags as $tag) {
            $name = strtolower($tag[1]);
            $key = '<' . $name . '>';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            preg_match_all('/([^\s"\'>\/=]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?/', $tag[2], $attrs);
            foreach ($attrs[1] as $attr) {
                $item = strtolower($attr) . ' on <' . $name . '>';
                $counts[$item] = ($counts[$item] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
