<?php

declare(strict_types=1);

namespace FluxImporter\Media;

/**
 * The images of a `portableText` field's HTML (EmDash's `portable-text-images.ts`; parity slice 9, spec I14). The HTML
 * comes from `PortableTextHtml`, so each `<img>` has a `src` normalized for the URL map. `urls()` lists them, and
 * `rewrite()` points each stored one at its attachment, as the block editor's image markup does (`src` and the class
 * `wp-image-<id>`), and leaves the dropped ones out. Both read the HTML with WordPress's HTML API (`HtmlTags`).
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
        $tags = new HtmlTags($html);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $src = $tags->text('src');
            if ('' !== $src && ! array_key_exists($src, $urls)) {
                $alt = $tags->text('alt');
                $urls[$src] = '' === $alt ? null : $alt;
            }
        }

        return $urls;
    }

    /**
     * The HTML with each image of `$stored` (URL => attachment id and URL) pointing at its attachment, and each image
     * of `$dropped` (URL => true) left out; any other image stays as it is. `$unremoved` counts the dropped images
     * whose tag the HTML API could not remove: only their sources went (fix round 2, N3).
     *
     * @param array<string, array{id: int, src: string}> $stored
     * @param array<string, true>                        $dropped
     */
    public static function rewrite(string $html, array $stored, array $dropped, int &$unremoved = 0): string
    {
        $tags = new HtmlTags($html);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $src = $tags->text('src');
            if (isset($dropped[$src])) {
                $unremoved += $tags->removeImage() ? 0 : 1;
                continue;
            }
            $item = $stored[$src] ?? null;
            if (null === $item) {
                continue;
            }
            $tags->set_attribute('src', $item['src']);
            $classes = array_values(array_filter(
                preg_split('/\s+/', $tags->text('class')) ?: [],
                static fn (string $c): bool => '' !== $c && 1 !== preg_match('/^wp-image-\d+$/D', $c),
            ));
            $classes[] = 'wp-image-' . $item['id'];
            $tags->set_attribute('class', implode(' ', $classes));
        }

        return $tags->get_updated_html();
    }
}
