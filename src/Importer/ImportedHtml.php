<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * Imported text that WordPress shows as HTML always goes through kses here, before it is written, whoever runs the
 * import (an administrator, a schedule or WP-CLI) and whatever `unfiltered_html` would let them save: a feed is never
 * trusted with scripts. Content, excerpts, captions and descriptions get the post allowlist (`wp_kses_post`), titles
 * the inline one WordPress gives titles (`wp_kses_data`'s). Neither keeps a `<script>`, a `<style>`, an event handler
 * or a `javascript:` URL.
 */
final class ImportedHtml
{
    /** Post fields that hold HTML, with the allowlist each gets. */
    public const POST_FIELDS = [
        'post_content' => 'post',
        'post_excerpt' => 'post',
        'post_content_filtered' => 'post',
        'post_title' => 'title',
    ];

    public static function content(string $html): string
    {
        return self::tagged($html) ? wp_kses_post($html) : $html;
    }

    public static function title(string $text): string
    {
        return self::tagged($text) ? wp_kses($text, 'data') : $text;
    }

    /**
     * Text without a `<` holds no tag, so nothing kses would take out; left alone, its bare `&`s stay as they are.
     */
    private static function tagged(string $text): bool
    {
        return str_contains($text, '<');
    }

    /**
     * The post fields of `$args` that hold HTML, sanitised; the others as they are.
     *
     * @param  array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function postArgs(array $args): array
    {
        foreach (self::POST_FIELDS as $field => $kind) {
            if (isset($args[$field]) && is_string($args[$field])) {
                $args[$field] = 'title' === $kind ? self::title($args[$field]) : self::content($args[$field]);
            }
        }

        return $args;
    }
}
