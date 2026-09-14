<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\MappingPreviewer;

/**
 * The destination keys a mapping may name, per entity type, and the post types and
 * taxonomies WordPress currently exposes.
 *
 * This is the server-side authority the AI suggester filters against and the source
 * the destination REST endpoints read from, so the wizard's pickers and the AI prompt
 * can never disagree about what a legal destination is. The wizard's
 * DestinationFieldPicker carries the same core list on the client; keep them in step.
 */
final class DestinationFields
{
    /** @var array<string, list<string>> */
    private const CORE = [
        'post' => [
            'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_name',
        ],
        'user' => ['user_login', 'user_email', 'user_pass', 'user_url', 'user_registered', 'display_name'],
        'term' => ['term_name', 'term_slug', 'term_description'],
    ];

    /**
     * @return list<string>
     */
    public function coreFields(string $entityType): array
    {
        return self::CORE[$entityType] ?? [];
    }

    /**
     * Public taxonomies registered on a post type. Only post importers assign terms.
     *
     * @return list<string>
     */
    public function taxonomiesFor(string $entityType, string $postType): array
    {
        if ('post' !== $entityType || '' === $postType) {
            return [];
        }
        $slugs = [];
        foreach (get_object_taxonomies($postType, 'objects') as $slug => $taxonomy) {
            if (is_object($taxonomy) && ! empty($taxonomy->public)) {
                $slugs[] = (string) $slug;
            }
        }
        return $slugs;
    }

    /**
     * @param string       $destination Destination key the mapping wants to write to.
     * @param string       $entityType  Entity type of the destination importer.
     * @param list<string> $taxonomies  Slugs from taxonomiesFor().
     */
    public function isAllowed(string $destination, string $entityType, array $taxonomies): bool
    {
        if (in_array($destination, $this->coreFields($entityType), true)) {
            return true;
        }
        $prefixes = MappingPreviewer::PREFIXES[$entityType] ?? null;
        if (null === $prefixes) {
            return false;
        }
        $meta = $prefixes['meta'];
        if (str_starts_with($destination, $meta)) {
            return 1 === preg_match('/^[a-z0-9_]+$/D', substr($destination, strlen($meta)));
        }
        if (isset($prefixes['tax']) && str_starts_with($destination, $prefixes['tax'])) {
            return in_array(substr($destination, strlen($prefixes['tax'])), $taxonomies, true);
        }
        return false;
    }

    /**
     * Every public post type, as the wizard and the AI vocabulary both need it.
     *
     * @return list<array{slug: string, label: string, hierarchical: bool}>
     */
    public function postTypes(): array
    {
        $rows = [];
        foreach (get_post_types(['public' => true], 'objects') as $slug => $object) {
            $props = (array) $object;
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) ($props['label'] ?? $slug),
                'hierarchical' => (bool) ($props['hierarchical'] ?? false),
            ];
        }

        return $rows;
    }

    /**
     * Every public taxonomy with the post types it applies to.
     *
     * @return list<array{slug: string, label: string, hierarchical: bool, post_types: list<string>}>
     */
    public function taxonomies(): array
    {
        $rows = [];
        foreach (get_taxonomies(['public' => true], 'objects') as $slug => $object) {
            $props = (array) $object;
            $rows[] = [
                'slug'         => (string) $slug,
                'label'        => (string) ($props['label'] ?? $slug),
                'hierarchical' => (bool) ($props['hierarchical'] ?? false),
                'post_types'   => array_values(array_map('strval', (array) ($props['object_type'] ?? []))),
            ];
        }

        return $rows;
    }
}
