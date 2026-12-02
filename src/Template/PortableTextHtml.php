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
 * @phpstan-type Issue array{code: string, message: string}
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

    /** @var Closure(string): string */
    private readonly Closure $sanitize;

    /**
     * @param (Closure(string): string)|null $sanitize The HTML sanitiser; `wp_kses_post` by default.
     */
    public function __construct(?Closure $sanitize = null)
    {
        $this->sanitize = $sanitize ?? static fn (string $html): string => wp_kses_post($html);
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
     * @param  array<string, mixed> $options The mapping: `format`, `unknownMarkup`.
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
        // Each image's source and each link's address are settled on the HTML as written, before the sanitiser drops
        // what it doesn't allow (a `data:` placeholder, `srcset`), so a lazy image keeps its real source (fix round 1,
        // I1).
        $addressed = self::addresses($html, $options);
        if ([] !== $addressed['errors']) {
            return ['html' => null, 'errors' => $addressed['errors'], 'warnings' => $addressed['warnings']];
        }
        $html = $addressed['html'];
        $clean = ($this->sanitize)($html);
        $removed = self::removed($html, $clean);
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
     * @param  array<string, mixed> $options
     * @return array{html: string, errors: list<Issue>, warnings: list<Issue>}
     */
    private static function addresses(string $html, array $options): array
    {
        if (false === stripos($html, '<a') && false === stripos($html, '<img')) {
            return ['html' => $html, 'errors' => [], 'warnings' => []];
        }
        $base = is_string($options['baseUrl'] ?? null) ? $options['baseUrl'] : null;
        $skip = 'skip' === ($options['images'] ?? 'import');
        $dropped = 0;
        $invalid = [];
        $cut = 0;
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
                $tags->removeTag();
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
                $tags->removeTag();
                continue;
            }
            // The image is the attachment the URL becomes: the remote file's other sources go.
            $tags->set_attribute('src', $url);
            foreach (['srcset', 'sizes', 'data-src', 'data-lazy-src', 'data-srcset', 'data-lazy-srcset'] as $name) {
                $tags->remove_attribute($name);
            }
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
            ? ['html' => $html, 'errors' => $issues, 'warnings' => $warnings]
            : ['html' => $html, 'errors' => [], 'warnings' => array_merge($warnings, $issues)];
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
     * The `srcset` candidate with the largest width (`480w`) or density (`2x`); the first when none says.
     */
    private static function widest(string $srcset): ?string
    {
        $best = null;
        $bestSize = -1.0;
        foreach (preg_split('/,\s+|,(?=\S+\s)/', $srcset) ?: [] as $candidate) {
            $parts = preg_split('/\s+/', trim($candidate)) ?: [];
            $url = $parts[0] ?? '';
            if ('' === $url || 1 === preg_match('/^data:/i', $url)) {
                continue;
            }
            $size = 1 === preg_match('/^(\d+(?:\.\d+)?)[wx]$/i', $parts[1] ?? '', $m) ? (float) $m[1] : 0.0;
            if ($size > $bestSize) {
                $best = $url;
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
