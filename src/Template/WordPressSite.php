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

    public function isCapabilityMeta(string $key): bool
    {
        return self::capabilityMeta($key);
    }

    /** @var array<string, bool> `capabilityMeta()`'s answers for this request, by key: a template's keys repeat. */
    private static array $answers = [];

    /**
     * `isCapabilityMeta()` for callers without a site (the writer's own check, Rulings 59, 60, 62): the key as
     * WordPress stores it, matched as text (`FieldTarget::isCapabilityKey()`, exact for the plain ASCII keys Ruling 62
     * lets a user have), then, as a backstop, compared by the database under the user meta column's own collation with
     * the keys that hold roles: the base prefix's two and, on a network, every site's two, in one `IN`. A plugin's own
     * `wp_myplugin_capabilities` is no such key. When that query fails, the key counts as a capability key.
     */
    public static function capabilityMeta(string $key): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $stored = FieldTarget::storedKey($key);
        $prefix = (string) $wpdb->base_prefix;
        if (FieldTarget::isCapabilityKey($stored, $prefix)) {
            return true;
        }
        $memo = $prefix . "\0" . get_current_network_id() . "\0" . $stored;
        if (isset(self::$answers[$memo])) {
            return self::$answers[$memo];
        }
        $prefixes = [$prefix];
        if (is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site) {
                $prefixes[] = $wpdb->get_blog_prefix((int) $site);
            }
        }
        $exact = [];
        foreach (array_unique($prefixes) as $one) {
            $exact[] = $one . 'capabilities';
            $exact[] = $one . 'user_level';
        }
        $in = implode(', ', array_fill(0, count($exact), '%s'));
        $value = self::collated();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a comparison, no table; one %s a key; the collation is checked
        // @phpstan-ignore argument.type
        $hit = $wpdb->get_var($wpdb->prepare("SELECT {$value} IN ({$in})", $stored, ...$exact));
        // phpcs:enable
        if (null === $hit) {
            // The comparison always answers 0 or 1, so no answer means the query failed: refuse the key (fail
            // closed), and don't remember it, so a later call asks again.
            return true;
        }
        self::$answers[$memo] = '1' === (string) $hit;

        return self::$answers[$memo];
    }

    /**
     * How the key is written in the comparison: under the user meta `meta_key` column's character set and collation
     * when the database says them (names checked against `[A-Za-z0-9_]+`), else under the connection's.
     */
    private static function collated(): string
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the column's collation
        $column = $wpdb->get_row($wpdb->prepare(
            'SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
            $wpdb->usermeta,
            'meta_key',
        ));
        // phpcs:enable
        $charset = is_object($column) ? (string) ($column->charset ?? '') : '';
        $collation = is_object($column) ? (string) ($column->collation ?? '') : '';
        $name = '/^[A-Za-z0-9_]+$/D';
        if (1 !== preg_match($name, $charset) || 1 !== preg_match($name, $collation)) {
            return '%s';
        }

        return "CONVERT(%s USING {$charset}) COLLATE {$collation}";
    }
}
