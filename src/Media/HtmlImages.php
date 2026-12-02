<?php

declare(strict_types=1);

namespace FluxImporter\Media;

/**
 * The images of a `portableText` field's HTML (EmDash's `portable-text-images.ts`; parity slice 9, spec I14). The HTML
 * comes from `PortableTextHtml`, so each `<img>` has a `src` normalized for the URL map. `urls()` lists them, and
 * `rewrite()` points each stored one at its attachment, as the block editor's image markup does (`src` and the class
 * `wp-image-<id>`), and leaves the dropped ones out.
 */
final class HtmlImages
{
    /**
     * Each distinct image URL in document order, with the alt of its first image (null for none).
     *
     * @return array<string, ?string>
     */
    public static function urls(string $html): array
    {
        $urls = [];
        HtmlTags::map($html, 'img', static function (array $a) use (&$urls): bool {
            $src = $a['src'] ?? '';
            if ('' !== $src && ! array_key_exists($src, $urls)) {
                $alt = trim($a['alt'] ?? '');
                $urls[$src] = '' === $alt ? null : $alt;
            }
            return true;
        });

        return $urls;
    }

    /**
     * The HTML with each image of `$stored` (URL => attachment id and URL) pointing at its attachment, and each image
     * of `$dropped` (URL => true) left out; any other image stays as it is.
     *
     * @param array<string, array{id: int, src: string}> $stored
     * @param array<string, true>                        $dropped
     */
    public static function rewrite(string $html, array $stored, array $dropped): string
    {
        return HtmlTags::map($html, 'img', static function (array $a) use ($stored, $dropped): array|bool|null {
            $src = $a['src'] ?? '';
            if (isset($dropped[$src])) {
                return null;
            }
            $item = $stored[$src] ?? null;
            if (null === $item) {
                return true;
            }
            $a['src'] = $item['src'];
            $class = 'wp-image-' . $item['id'];
            $classes = array_values(array_filter(
                preg_split('/\s+/', trim($a['class'] ?? '')) ?: [],
                static fn (string $c): bool => '' !== $c && 1 !== preg_match('/^wp-image-\d+$/D', $c),
            ));
            $classes[] = $class;
            $a['class'] = implode(' ', $classes);

            return $a;
        });
    }
}
