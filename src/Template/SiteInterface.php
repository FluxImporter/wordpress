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

    /**
     * A `blocks` mapping's layout as `Contexts::scan()` reads it (parity slice 10, spec B1, B14): how many image
     * placeholders it has and, by block, the placeholders it leaves as written, and those inside a larger link or image
     * URL; by pattern, the placeholders of the patterns it references. Null when the pattern doesn't exist.
     *
     * @return array{
     *     images: int,
     *     unsupported: array<string, list<string>>,
     *     partialLinks?: array<string, list<string>>,
     *     partialImages?: array<string, list<string>>,
     *     nested?: array<string, list<string>>
     * }|null
     */
    public function layout(string $pattern): ?array;

    /** The site's timezone setting as an IANA name or offset, for `tz: "site"`. */
    public function timezone(): string;

    /**
     * Whether writing the user meta key would grant roles or capabilities (`FieldTarget::isCapabilityKey()` with the
     * site's table prefix, and as the database compares keys; Ruling 59).
     */
    public function isCapabilityMeta(string $key): bool;
}
