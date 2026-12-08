<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Blocks;

use InvalidArgumentException;
use WP_Block_Patterns_Registry;
use WP_Post;

/**
 * Where a `blocks` mapping's layout comes from (parity slice 10, spec B2; template-format.md §4): a pattern of only
 * digits is a synced pattern (a `wp_block` post) that exists outside the Trash, anything else a registered pattern
 * (`namespace/name`, theme patterns included), read as core reads it, with its block hooks. A job reads it once.
 *
 * @phpstan-type Block array{
 *     blockName: string|null,
 *     attrs: array<mixed>,
 *     innerBlocks: list<array<mixed>>,
 *     innerHTML: string,
 *     innerContent: list<string|null>
 * }
 */
final class BlockLayout
{
    /**
     * The layout's serialized blocks, or null when the pattern doesn't exist.
     */
    public static function find(string $pattern): ?string
    {
        if (1 === preg_match('/^[0-9]+$/D', $pattern)) {
            $post = get_post((int) $pattern);
            if (
                ! $post instanceof WP_Post || 'wp_block' !== $post->post_type
                || in_array($post->post_status, ['trash', 'auto-draft'], true)
            ) {
                return null;
            }
            return $post->post_content;
        }
        $found = WP_Block_Patterns_Registry::get_instance()->get_registered($pattern);

        return is_array($found) && is_string($found['content'] ?? null) ? $found['content'] : null;
    }

    /**
     * The layout's parsed blocks, copied: a synced pattern's own blocks, never a `core/block` reference to it.
     *
     * @return list<Block>
     * @throws InvalidArgumentException When the pattern doesn't exist.
     */
    public static function load(string $pattern): array
    {
        $content = self::find($pattern);
        if (null === $content) {
            throw new InvalidArgumentException(sprintf('Pattern "%s" does not exist', $pattern));
        }

        return array_map(self::shape(...), array_values(parse_blocks($content)));
    }

    /**
     * A parsed block as `serialize_blocks()` reads it, inner blocks included, whatever a fill left in it.
     *
     * @param  array<mixed> $block
     * @return Block
     */
    public static function shape(array $block): array
    {
        $inner = is_array($block['innerBlocks'] ?? null) ? array_filter($block['innerBlocks'], 'is_array') : [];
        $content = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : [];

        return [
            'blockName' => is_string($block['blockName'] ?? null) ? $block['blockName'] : null,
            'attrs' => is_array($block['attrs'] ?? null) ? $block['attrs'] : [],
            'innerBlocks' => array_values(array_map(self::shape(...), $inner)),
            'innerHTML' => is_string($block['innerHTML'] ?? null) ? $block['innerHTML'] : '',
            'innerContent' => array_values(array_filter(
                $content,
                static fn (mixed $piece): bool => null === $piece || is_string($piece),
            )),
        ];
    }
}
