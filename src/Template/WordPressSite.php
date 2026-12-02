<?php

declare(strict_types=1);

namespace FluxImporter\Template;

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
