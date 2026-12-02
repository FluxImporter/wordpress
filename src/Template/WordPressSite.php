<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Blocks\BlockLayout;
use FluxImporter\Blocks\Contexts;

/**
 * The site as WordPress describes it.
 */
final class WordPressSite implements SiteInterface
{
    public function postTypeExists(string $postType): bool
    {
        return post_type_exists($postType);
    }

    public function taxonomyExists(string $taxonomy): bool
    {
        return taxonomy_exists($taxonomy);
    }

    /**
     * @return list<string>
     */
    public function taxonomiesOf(string $postType): array
    {
        return array_values(array_map('strval', get_object_taxonomies($postType)));
    }

    public function isHierarchical(string $taxonomy): bool
    {
        return is_taxonomy_hierarchical($taxonomy);
    }

    public function acfActive(): bool
    {
        return function_exists('update_field');
    }

    public function supportsThumbnails(string $postType): bool
    {
        return post_type_supports($postType, 'thumbnail');
    }

    /**
     * @return array{
     *     images: int,
     *     unsupported: array<string, list<string>>,
     *     partialLinks?: array<string, list<string>>,
     *     partialImages?: array<string, list<string>>,
     *     nested?: array<string, list<string>>
     * }|null
     */
    public function layout(string $pattern): ?array
    {
        $content = BlockLayout::find($pattern);
        if (null === $content) {
            return null;
        }
        $scan = Contexts::scan(parse_blocks($content));

        return [
            'images' => $scan['images'],
            'unsupported' => $scan['unsupported'],
            'partialLinks' => $scan['partialLinks'],
            'partialImages' => $scan['partialImages'],
            'nested' => $scan['nested'],
        ];
    }

    /**
     * `timezone_string`, or for a site set to a UTC offset, that offset (`+05:30`), which Zone reads.
     */
    public function timezone(): string
    {
        $name = (string) get_option('timezone_string', '');
        if ('' !== $name) {
            return $name;
        }
        $offset = (float) get_option('gmt_offset', 0);
        $minutes = (int) round($offset * 60);

        return 0 === $minutes ? 'UTC' : Zone::formatOffset($minutes, 'short');
    }
}
