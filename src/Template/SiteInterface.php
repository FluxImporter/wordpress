<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * What job creation reads from the site to check a template (TemplateValidator::checkSite()).
 */
interface SiteInterface
{
    public function postTypeExists(string $postType): bool;

    public function taxonomyExists(string $taxonomy): bool;

    /**
     * @return list<string> The taxonomies registered for the post type.
     */
    public function taxonomiesOf(string $postType): array;

    public function isHierarchical(string $taxonomy): bool;

    public function acfActive(): bool;

    /** Whether the post type has featured images (`post_type_supports($postType, 'thumbnail')`). */
    public function supportsThumbnails(string $postType): bool;

    /** The site's timezone setting as an IANA name or offset, for `tz: "site"`. */
    public function timezone(): string;
}
