<?php

declare(strict_types=1);

namespace FluxImporter\Media;

/**
 * The images of a `portableText` field's HTML (EmDash's `portable-text-images.ts`; parity slice 9, spec I14). The HTML
 * comes from `PortableTextHtml`, so each `<img>` has a `src` normalized for the URL map. `images()` lists them, and
 * `rewrite()` points each stored one at its attachment, as the block editor's image markup does (`src` and the class
 * `wp-image-<id>`), and leaves the dropped ones out. Both read the HTML with WordPress's HTML API (`HtmlTags`).
 *
 * Wave 3 (template-format.md §12.2): an `<img>` may carry an attachment's identity and refresh data as
 * `data-flux-attachment-id` (1 to 200 characters, required for the others to count), `data-flux-attachment-ref` and
 * `data-flux-attachment-expires`. `images()` keys such an image by the attachment's media key (`Attachment::key()`),
 * whatever its signed URL, and `rewrite()` matches it the same way and removes the three attributes from every image,
 * so the stored post content keeps none.
 *
 * Wave 7 (template-format.md §12.3): `data-flux-attachment-auth="source"` on such an image says its URL needs the
 * source's credentials, as an attachment's `auth` does; without the id it counts for nothing. It is removed too.
 */
final class HtmlImages
{
    public const ID_ATTRIBUTE = 'data-flux-attachment-id';

    public const REF_ATTRIBUTE = 'data-flux-attachment-ref';

    public const EXPIRES_ATTRIBUTE = 'data-flux-attachment-expires';

    public const AUTH_ATTRIBUTE = 'data-flux-attachment-auth';

    private const ATTRIBUTES = [self::ID_ATTRIBUTE, self::REF_ATTRIBUTE, self::EXPIRES_ATTRIBUTE, self::AUTH_ATTRIBUTE];

    /**
     * Each distinct image in document order, by its identity: the attachment's media key for an image with a valid
     * `data-flux-attachment-id`, else its URL. The first image of an identity gives its URL, alt, refresh data and
     * `auth`. A `refresh` outside 1 to 500 characters, an `expiresAt` that isn't an ISO 8601 time with a zone, or an
     * `auth` other than `source`, is ignored.
     *
     * @return array<string, array{url: string, alt: ?string, key: ?string, refresh: ?string, expiresAt: ?string,
     *     auth: ?string}>
     */
    public static function images(string $html): array
    {
        $images = [];
        $tags = new HtmlTags($html);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $src = $tags->text('src');
            if ('' === $src) {
                continue;
            }
            $key = self::key($tags);
            $identity = $key ?? $src;
            if (array_key_exists($identity, $images)) {
                continue;
            }
            $alt = $tags->text('alt');
            $refresh = null === $key ? null : $tags->get_attribute(self::REF_ATTRIBUTE);
            $expires = null === $key ? null : $tags->get_attribute(self::EXPIRES_ATTRIBUTE);
            $auth = null === $key ? null : $tags->get_attribute(self::AUTH_ATTRIBUTE);
            $images[$identity] = [
                'url' => $src,
                'alt' => '' === $alt ? null : $alt,
                'key' => $key,
                'refresh' => Attachment::isRef($refresh) ? $refresh : null,
                'expiresAt' => is_string($expires) && null !== Attachment::expiry($expires) ? $expires : null,
                'auth' => Attachment::AUTH_SOURCE === $auth ? Attachment::AUTH_SOURCE : null,
            ];
        }

        return $images;
    }

    /**
     * The HTML with each image of `$stored` (identity => attachment id and URL) pointing at its attachment, and each
     * image of `$dropped` (identity => true) left out; any other image stays as it is. An image's identity is as
     * `images()` gives it. Every image loses its `data-flux-attachment-*` attributes. `$unremoved` counts the dropped
     * images whose tag the HTML API could not remove: only their sources went (fix round 2, N3).
     *
     * @param array<string, array{id: int, src: string}> $stored
     * @param array<string, true>                        $dropped
     */
    public static function rewrite(string $html, array $stored, array $dropped, int &$unremoved = 0): string
    {
        $tags = new HtmlTags($html);
        while ($tags->next_tag(['tag_name' => 'img'])) {
            $identity = self::key($tags) ?? $tags->text('src');
            if (isset($dropped[$identity]) && $tags->removeImage()) {
                continue;
            }
            foreach (self::ATTRIBUTES as $name) {
                $tags->remove_attribute($name);
            }
            if (isset($dropped[$identity])) {
                ++$unremoved;
                continue;
            }
            $item = $stored[$identity] ?? null;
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

    /**
     * The media key of the current image's attachment id, or null when it has none of 1 to 200 characters.
     */
    private static function key(HtmlTags $tags): ?string
    {
        $id = $tags->get_attribute(self::ID_ATTRIBUTE);
        if (! is_string($id)) {
            return null;
        }
        $length = mb_strlen($id, 'UTF-8');

        return $length < 1 || $length > Attachment::MAX_ID_LENGTH ? null : Attachment::keyOf($id);
    }
}
