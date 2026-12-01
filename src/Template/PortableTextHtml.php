<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use Closure;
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

        return ['html' => '' === trim($clean) ? null : $clean, 'errors' => $errors, 'warnings' => $warnings];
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
