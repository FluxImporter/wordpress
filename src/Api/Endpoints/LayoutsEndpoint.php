<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Blocks\Contexts;
use WP_Block_Patterns_Registry;
use WP_Post;
use WP_REST_Response;

/**
 * `GET layouts` (parity slice 10, spec B15): the patterns a `blocks` mapping can use as its layout, for the Map step's
 * picker (Task 15). Synced patterns (`wp_block` posts outside the Trash, by title, at most `MAX_SYNCED`) come first,
 * by ID; then registered patterns, theme patterns included, by name. Each lists its placeholders in supported
 * contexts, how many are images (each counts toward the template's 5 image and file mappings), and by block the
 * placeholders it leaves as written.
 */
final class LayoutsEndpoint extends BaseEndpoint
{
    public const MAX_SYNCED = 200;

    public function register(): void
    {
        $this->registerRoute('layouts', ['callback' => fn (): WP_REST_Response => $this->list()]);
    }

    public function list(): WP_REST_Response
    {
        $items = [];
        $synced = get_posts([
            'post_type' => 'wp_block',
            'post_status' => ['publish', 'future', 'draft', 'pending', 'private'],
            'numberposts' => self::MAX_SYNCED, // phpcs:ignore WordPress.WP.PostsPerPage -- bounded list for a picker.
            'orderby' => 'title',
            'order' => 'ASC',
        ]);
        foreach ($synced as $post) {
            if (! $post instanceof WP_Post) {
                continue;
            }
            $unsynced = 'unsynced' === get_post_meta($post->ID, 'wp_pattern_sync_status', true);
            $kind = $unsynced ? 'unsynced' : 'synced';
            $items[] = self::item((string) $post->ID, $post->post_title, $kind, $post->post_content);
        }
        foreach (WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern) {
            if (! is_string($pattern['name'] ?? null)) {
                continue;
            }
            $items[] = self::item(
                $pattern['name'],
                is_string($pattern['title'] ?? null) ? $pattern['title'] : $pattern['name'],
                'registered',
                is_string($pattern['content'] ?? null) ? $pattern['content'] : '',
            );
        }

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(string $pattern, string $title, string $kind, string $content): array
    {
        $scan = Contexts::scan(parse_blocks($content));

        return [
            'pattern' => $pattern,
            'title' => $title,
            'kind' => $kind,
            'placeholders' => $scan['placeholders'],
            'images' => $scan['images'],
            'unsupported' => (object) $scan['unsupported'],
        ];
    }
}
