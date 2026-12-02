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
        $clean = ($this->sanitize)($html);
        $removed = self::removed($html, $clean);
        $errors = [];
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
        $addressed = self::addresses($clean, $options);
        $warnings = array_merge($warnings, $addressed['warnings']);
        if ([] !== $addressed['errors']) {
            return ['html' => null, 'errors' => $addressed['errors'], 'warnings' => $warnings];
        }
        $clean = $addressed['html'];

        return ['html' => '' === trim($clean) ? null : $clean, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Links and images against the mapping's `baseUrl` (parity slice 9, spec I14, I15; EmDash's `safeHref` and the
     * walker's `image()`): a relative link resolves, or without a base keeps its text and loses its address
     * (`link_dropped`); `images: "skip"` leaves every image out; an image's `src` (or `data-src` for an empty or
     * `data:` one) is resolved and normalized for the URL map, alt cut to 1,000 characters (`alt_truncated`), and one
     * that can't be is left out (`image_dropped`) or, with `imageErrors: "fail"`, fails `invalid_media_url`.
     *
     * @param  array<string, mixed> $options
     * @return array{html: string, errors: list<Issue>, warnings: list<Issue>}
     */
    private static function addresses(string $html, array $options): array
    {
        $base = is_string($options['baseUrl'] ?? null) ? $options['baseUrl'] : null;
        $dropped = 0;
        $html = HtmlTags::map($html, 'a', static function (array $a) use ($base, &$dropped): array|bool {
            $href = trim($a['href'] ?? '');
            if ('' === $href || str_starts_with($href, '#') || MediaUrl::hasScheme($href)) {
                return true;
            }
            $resolved = MediaUrl::resolve($href, $base);
            if (null === $resolved) {
                ++$dropped;
                unset($a['href']);
                return $a;
            }
            $a['href'] = $resolved;
            return $a;
        });
        $warnings = [];
        if ($dropped > 0) {
            $warnings[] = ['code' => 'link_dropped', 'message' => sprintf(
                'Kept the text of %s without the address: a relative address needs the mapping\'s baseUrl',
                self::plural($dropped, 'link'),
            )];
        }
        if ('skip' === ($options['images'] ?? 'import')) {
            return ['html' => HtmlTags::map($html, 'img', static fn (): ?array => null), 'errors' => [],
                'warnings' => $warnings];
        }
        $invalid = [];
        $cut = 0;
        $html = HtmlTags::map($html, 'img', static function (array $a) use ($base, &$invalid, &$cut): ?array {
            $src = trim($a['src'] ?? '');
            $lazy = trim($a['data-src'] ?? '');
            $raw = ('' === $src || 1 === preg_match('/^data:/i', $src)) && '' !== $lazy ? $lazy : $src;
            if ('' === $raw) {
                return null;
            }
            $absolute = MediaUrl::resolve($raw, $base);
            try {
                if (null === $absolute) {
                    throw new MediaError('invalid_media_url', 'A relative URL needs the mapping\'s baseUrl');
                }
                $url = MediaUrl::normalize($absolute);
            } catch (MediaError $e) {
                $invalid[] = self::shownUrl($raw) . ': ' . $e->getMessage();
                return null;
            }
            // The image is the attachment the URL becomes: other sources of the remote file go.
            unset($a['data-src'], $a['srcset'], $a['sizes']);
            $a = ['src' => $url] + $a;
            $alt = trim($a['alt'] ?? '');
            if (mb_strlen($alt) > self::MAX_ALT_LENGTH) {
                $alt = mb_substr($alt, 0, self::MAX_ALT_LENGTH);
                ++$cut;
            }
            if (isset($a['alt'])) {
                $a['alt'] = $alt;
            }
            return $a;
        });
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
