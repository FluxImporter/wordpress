<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Blocks\Contexts;
use WP_Block_Patterns_Registry;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET layouts` (parity slice 10, spec B15): the patterns a `blocks` mapping can use as its layout, for the Map step's
 * picker (Task 15). Synced patterns (`wp_block` posts outside the Trash, by title, then ID) come first, then
 * registered patterns, theme patterns included, by name. Each lists its placeholders in supported contexts, how many
 * are images (each counts toward the template's 5 image and file mappings), and by block the placeholders it leaves as
 * written and those inside a larger link or image URL, and by pattern the placeholders of the patterns it references.
 *
 * Paged (fix round 1, M6): `limit` (default 100, at most 200) and the `cursor` the previous page gave.
 */
final class LayoutsEndpoint extends BaseEndpoint
{
    public const LIST_LIMIT = 100;

    public const LIST_MAX = 200;

    /** The statuses of a synced pattern that can be a layout (`BlockLayout::find()`). */
    private const STATUSES = ['publish', 'future', 'draft', 'pending', 'private'];

    public function register(): void
    {
        $this->registerRoute('layouts', ['callback' => fn (WP_REST_Request $r): WP_REST_Response => $this->list($r)]);
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        $limit = $request->get_param('limit');
        $limit = is_numeric($limit) ? max(1, min(self::LIST_MAX, (int) $limit)) : self::LIST_LIMIT;
        $cursor = $request->get_param('cursor');
        $offset = is_numeric($cursor) ? max(0, (int) $cursor) : 0;

        $query = new WP_Query([
            'post_type' => 'wp_block',
            'post_status' => self::STATUSES,
            'posts_per_page' => $limit, // phpcs:ignore WordPress.WP.PostsPerPage -- a page of the picker's list.
            'offset' => $offset,
            'orderby' => ['title' => 'ASC', 'ID' => 'ASC'],
            'ignore_sticky_posts' => true,
        ]);
        $synced = (int) $query->found_posts;
        if ([] === $query->posts && $offset > 0) {
            // WordPress counts the rows only when the page has some: past the synced patterns, count them alone.
            $synced = (int) (new WP_Query([
                'post_type' => 'wp_block',
                'post_status' => self::STATUSES,
                'posts_per_page' => 1,
                'fields' => 'ids',
            ]))->found_posts;
        }
        $items = [];
        foreach ($query->posts as $post) {
            if (! $post instanceof WP_Post) {
                continue;
            }
            $unsynced = 'unsynced' === get_post_meta($post->ID, 'wp_pattern_sync_status', true);
            $kind = $unsynced ? 'unsynced' : 'synced';
            $items[] = self::item((string) $post->ID, $post->post_title, $kind, $post->post_content);
        }
        $registered = self::registered();
        $from = max(0, $offset - $synced);
        foreach (array_slice($registered, $from, $limit - count($items)) as $pattern) {
            $items[] = self::item($pattern['name'], $pattern['title'], 'registered', $pattern['content']);
        }
        $total = $synced + count($registered);
        $next = $offset + count($items);
        $answer = ['items' => $items, 'hasMore' => $next < $total, 'total' => $total];
        if ($next < $total) {
            $answer['cursor'] = (string) $next;
        }

        return new WP_REST_Response($answer);
    }

    /**
     * The registered patterns, by name.
     *
     * @return list<array{name: string, title: string, content: string}>
     */
    private static function registered(): array
    {
        $patterns = [];
        foreach (WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern) {
            if (! is_string($pattern['name'] ?? null)) {
                continue;
            }
            $patterns[] = [
                'name' => $pattern['name'],
                'title' => is_string($pattern['title'] ?? null) ? $pattern['title'] : $pattern['name'],
                'content' => is_string($pattern['content'] ?? null) ? $pattern['content'] : '',
            ];
        }
        usort($patterns, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $patterns;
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
            'partialLinks' => (object) $scan['partialLinks'],
            'partialImages' => (object) $scan['partialImages'],
            'nested' => (object) $scan['nested'],
        ];
    }
}
