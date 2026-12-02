<?php

declare(strict_types=1);

namespace FluxImporter\Blocks;

/**
 * The supported contexts of template-format.md §4 (parity slice 10, spec B5), by core block, as `block.json` of
 * WordPress 6.5, 6.9.12 and 7.1.5 defines each attribute (spec §6). Anything else is left as written.
 *
 * - Rich text: the text inside the attribute's selector element, in the block's own HTML.
 * - Links: the `href` of an `<a>` inside that rich text, or of any `<a>` of the blocks in `LINKS`.
 * - Alt: `<img alt>` of the blocks in `ALT`; `core/cover` keeps `alt` as a comment attribute.
 * - Images: `<img src>` of `core/image` and `core/media-text`, the `url` comment attribute of `core/cover`; the
 *   attachment id goes in the attribute `IMAGE` names.
 */
final class Contexts
{
    /** A placeholder: `{{`, optional spaces, a path, optional spaces, `}}`. */
    public const PLACEHOLDER = '/\{\{\s*([^{}]+?)\s*\}\}/';

    /** An attribute that is one placeholder and nothing else: an image context (spec B9). */
    public const ONE_PLACEHOLDER = '/^\s*\{\{\s*([^{}]+?)\s*\}\}\s*$/D';

    /** Rich text, by block: the tag names whose text is the block's rich text. */
    public const TEXT = [
        'core/paragraph' => ['P'],
        'core/heading' => ['H1', 'H2', 'H3', 'H4', 'H5', 'H6'],
        'core/list-item' => ['LI'],
        'core/quote' => ['BLOCKQUOTE', 'CITE'],
        'core/pullquote' => ['P', 'CITE'],
        'core/verse' => ['PRE'],
        'core/preformatted' => ['PRE'],
        'core/code' => ['CODE'],
        'core/details' => ['SUMMARY'],
        'core/table' => ['FIGCAPTION', 'TD', 'TH'],
        'core/button' => ['A', 'BUTTON'],
        'core/image' => ['FIGCAPTION'],
    ];

    /** Blocks where the `href` of any `<a>` is a link: the button's `url`, the image's and media-text's `href`. */
    public const LINKS = ['core/button', 'core/image', 'core/media-text'];

    /** Blocks whose `<img alt>` is alt text. */
    public const ALT = ['core/image', 'core/media-text'];

    /** Image contexts, by block: the comment attribute that holds the attachment id. */
    public const IMAGE = ['core/image' => 'id', 'core/media-text' => 'mediaId', 'core/cover' => 'id'];

    /** The class of `core/cover`'s background element, an `<img>` or (fixed or repeated) a `<div>`. */
    public const COVER_BACKGROUND = 'wp-block-cover__image-background';

    /**
     * Whether a block has any supported context.
     */
    public static function supports(string $block): bool
    {
        return isset(self::TEXT[$block]) || isset(self::IMAGE[$block]) || in_array($block, self::LINKS, true);
    }

    /**
     * What a layout holds (spec B14): the paths of its placeholders in supported contexts, in order and once each; how
     * many image contexts it has (each counts toward the template's image and file mappings, spec B1); by block name,
     * the placeholders left as written, and those inside a larger link or image URL (fix round 1, M1); and by pattern,
     * the placeholders of the synced or registered patterns it references, which are never filled (M7).
     *
     * @param  array<array<string, mixed>> $blocks
     * @return array{
     *     placeholders: list<string>,
     *     images: int,
     *     unsupported: array<string, list<string>>,
     *     partialLinks: array<string, list<string>>,
     *     partialImages: array<string, list<string>>,
     *     nested: array<string, list<string>>
     * }
     */
    public static function scan(array $blocks): array
    {
        return (new PlaceholderFiller())->scan($blocks);
    }
}
