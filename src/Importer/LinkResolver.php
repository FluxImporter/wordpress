<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use Closure;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Template;
use FluxImporter\Template\ValueConverters;
use WP_Post;
use WP_Role;
use WP_Term;
use WP_User;

/**
 * Looks up what a mapped record links to before it is planned (parity slice 11; EmDash's `resolveLinks`,
 * engine/resolve.ts): its references, and the values of `post_author`, `post_parent`, a term's `parent` and `role`.
 * Each value becomes what is written (IDs; the role as given), and each miss an error on the record, so it fails
 * without a write, in a dry run as in a real run. Nothing is created.
 *
 * @phpstan-type Found array{value: mixed}|array{code: string, message: string}
 */
final class LinkResolver
{
    /** How a dry run shows a key an earlier record of the same dry run would create (spec D6). */
    public const NEW_POST = '%s (new post)';

    /**
     * A role with one of these, or with any `manage_network*` capability, can manage the site, the network or its
     * users, or run code, so a feed can't give it (spec D10, widened by Rulings 59 and 60).
     */
    public const REFUSED_CAPABILITIES = [
        'manage_options',
        'promote_users',
        'edit_users',
        'create_users',
        'delete_users',
        // Each of these lets the user run code on the site (Ruling 60).
        'install_plugins',
        'install_themes',
        'activate_plugins',
        'edit_plugins',
        'edit_themes',
        'update_core',
        'edit_files',
    ];

    /** Any capability that starts with this manages the network (`manage_network`, `manage_network_users`, …). */
    public const REFUSED_PREFIX = 'manage_network';

    /** The statuses a reference never finds, as `post_status: "any"` leaves them out. */
    private const HIDDEN = ['trash', 'auto-draft'];

    /** An ID as its own digits: `12`, never `012` or `12.0`. */
    private const ID = '/^[1-9][0-9]*$/D';

    /**
     * Resolves the record's links in template order (spec D11). Asked only for a record the template mapped without
     * an error. `$plannedKey`, in a dry run, says whether an earlier record of it plans to create the post with a key
     * (spec D6).
     *
     * @param (Closure(string): bool)|null $plannedKey
     */
    public function resolve(Template $t, MappedRecord $mapped, ?Closure $plannedKey = null): void
    {
        $entity = $t->entity() ?? 'post';
        $hint = RecordWriter::hint($t);
        foreach ($mapped->fields as $field => $value) {
            $field = (string) $field; // A numeric name such as "2024" is an integer key in PHP.
            $mapping = $t->fields()[$field] ?? [];
            if ('reference' === ($mapping['type'] ?? null)) {
                if ('post' === $entity) {
                    $this->references($mapped, $field, $hint, $mapping, $value, $plannedKey);
                }
                continue;
            }
            if (null === $value) {
                continue;
            }
            $check = match ($entity . ':' . $field) {
                'post:post_author' => static fn (string $v): array => self::author($v),
                'post:post_parent' => static fn (string $v): array => self::parent($hint, $v),
                'term:parent' => static fn (string $v): array => self::termParent($hint, $v),
                'user:role' => static fn (string $v): array => self::role($v),
                default => null,
            };
            if (null === $check) {
                continue;
            }
            $text = ValueConverters::scalarText($value);
            if (null === $text) {
                $mapped->addError($field, 'not_scalar', ValueConverters::NOT_SCALAR_MESSAGE);
                continue;
            }
            $text = ValueConverters::jsTrim($text);
            if ('' === $text) {
                $mapped->fields[$field] = null;
                continue;
            }
            $found = $check($text);
            if (array_key_exists('value', $found)) {
                $mapped->fields[$field] = $found['value'];
            } else {
                $mapped->addError($field, $found['code'], $found['message']);
            }
        }
    }

    /**
     * A reference mapping's items as post IDs of the template's post type (spec D2-D6): one ID for `post_parent`, a
     * list for any other target; null for none. Each miss is an error of its own, as on EmDash.
     *
     * @param array<string, mixed>         $mapping
     * @param (Closure(string): bool)|null $plannedKey
     */
    private function references(
        MappedRecord $mapped,
        string $field,
        string $postType,
        array $mapping,
        mixed $items,
        ?Closure $plannedKey
    ): void {
        if (! is_array($items)) {
            $mapped->fields[$field] = null;
            return;
        }
        $match = (string) ($mapping['match'] ?? 'id');
        $ids = [];
        $failed = false;
        foreach ($items as $item) {
            $item = (string) $item;
            $found = match ($match) {
                'slug' => self::bySlug($postType, $item),
                'key' => self::byKey($postType, $item),
                default => self::byId($postType, $item),
            };
            if (null === $found && 'key' === $match && null !== $plannedKey && $plannedKey($item)) {
                $found = sprintf(self::NEW_POST, $item);
            }
            if (is_int($found) || is_string($found)) {
                $ids[] = $found;
                continue;
            }
            $failed = true;
            if (null === $found) {
                $mapped->addError($field, 'reference_not_found', self::notFound($postType, $match, $item));
            } else {
                $mapped->addError($field, $found['code'], $found['message']);
            }
        }
        if ($failed) {
            return;
        }
        $mapped->fields[$field] = 'post_parent' === $field ? ($ids[0] ?? null) : ([] === $ids ? null : $ids);
    }

    /**
     * EmDash's `NOT_FOUND_BY` (engine/resolve.ts), for a post type.
     */
    private static function notFound(string $postType, string $match, string $item): string
    {
        return match ($match) {
            'slug' => sprintf('No post of type "%s" has the slug "%s"', $postType, $item),
            'key' => sprintf('No post of type "%s" was imported with the key "%s"', $postType, $item),
            default => sprintf('No post of type "%s" has the ID "%s"', $postType, $item),
        };
    }

    private static function byId(string $postType, string $item): ?int
    {
        if (1 !== preg_match(self::ID, $item)) {
            return null;
        }

        return self::isPostOf((int) $item, $postType) ? (int) $item : null;
    }

    /**
     * The post whose `post_name` is the item exactly, or the percent-encoded form WordPress stores for a non-ASCII one.
     *
     * @return int|array{code: string, message: string}|null
     */
    private static function bySlug(string $postType, string $item): int|array|null
    {
        $names = [$item];
        if (1 === preg_match('/[\x80-\xff]/', $item)) {
            $names[] = utf8_uri_encode($item, 200);
        }
        $posts = get_posts([
            'post_type' => $postType,
            'post_status' => 'any',
            'name' => $item,
            'posts_per_page' => 10,
            'orderby' => 'ID',
            'order' => 'ASC',
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            // Looked up by the entry's own key, so other plugins' query filters must not hide or add rows.
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
            'suppress_filters' => true,
        ]);
        // WordPress cleans the slug it is asked for, and the column compares without case: the slug must be as written.
        $ids = [];
        foreach ($posts as $post) {
            if ($post instanceof WP_Post && in_array($post->post_name, $names, true)) {
                $ids[] = $post->ID;
            }
        }
        if (count($ids) > 1) {
            return [
                'code' => 'ambiguous_reference',
                'message' => sprintf('More than one post of type "%s" has the slug "%s"', $postType, $item),
            ];
        }

        return $ids[0] ?? null;
    }

    /**
     * The post the plugin imported with the key, whatever template wrote it.
     *
     * @return int|array{code: string, message: string}|null
     */
    private static function byKey(string $postType, string $item): int|array|null
    {
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the key lookup
        $ids = get_posts([
            'post_type' => $postType,
            'post_status' => 'any',
            'meta_key' => Migrator::META_KEY,
            'meta_value' => $item,
            'posts_per_page' => 10,
            'fields' => 'ids',
            'no_found_rows' => true,
            'update_post_term_cache' => false,
            // Looked up by the entry's own key, so other plugins' query filters must not hide or add rows.
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
            'suppress_filters' => true,
        ]);
        // phpcs:enable
        // The meta column compares without case or accents; a key is matched as written, as EmDash's link is.
        $ids = array_values(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $item === get_post_meta($id, Migrator::META_KEY, true),
        ));
        if (count($ids) > 1) {
            return [
                'code' => 'ambiguous_source_id',
                'message' => sprintf('More than one post of type "%s" has the key "%s"', $postType, $item),
            ];
        }

        return [] === $ids ? null : (int) $ids[0];
    }

    private static function isPostOf(int $id, string $postType): bool
    {
        $post = get_post($id);

        return $post instanceof WP_Post && $postType === $post->post_type
            && ! in_array($post->post_status, self::HIDDEN, true);
    }

    /**
     * A user of this site by ID, then login, then email (spec D7). On a network, a user who isn't a member of this site
     * is passed over.
     *
     * @return Found
     */
    private static function author(string $text): array
    {
        $tries = 1 === preg_match(self::ID, $text) ? ['id', 'login', 'email'] : ['login', 'email'];
        foreach ($tries as $by) {
            $user = get_user_by($by, 'id' === $by ? (int) $text : $text);
            if (! $user instanceof WP_User) {
                continue;
            }
            // `get_user_by()` cleans a login first, so the one it finds must be the one asked for.
            $same = match ($by) {
                'login' => 0 === strcasecmp($user->user_login, $text),
                'email' => 0 === strcasecmp($user->user_email, $text),
                default => true,
            };
            if ($same && (! is_multisite() || is_user_member_of_blog($user->ID))) {
                return ['value' => $user->ID];
            }
        }

        return [
            'code' => 'author_not_found',
            'message' => sprintf('No user of this site has the ID, login or email "%s"', $text),
        ];
    }

    /**
     * `post_parent` from text or a number (spec D8): `0`, or the ID of a post of the template's post type.
     *
     * @return Found
     */
    private static function parent(string $postType, string $text): array
    {
        if ('0' === $text) {
            return ['value' => 0];
        }
        if (null !== self::byId($postType, $text)) {
            return ['value' => (int) $text];
        }

        return [
            'code' => 'parent_not_found',
            'message' => sprintf('No post of type "%s" has the ID "%s"', $postType, $text),
        ];
    }

    /**
     * A term's `parent` (spec D9): a term of the taxonomy by slug, then name (exactly, then ignoring case), then ID;
     * `0` is the top level.
     *
     * @return Found
     */
    private static function termParent(string $taxonomy, string $text): array
    {
        $term = get_term_by('slug', sanitize_title($text), $taxonomy);
        if ($term instanceof WP_Term) {
            return ['value' => $term->term_id];
        }
        $named = get_terms([
            'taxonomy' => $taxonomy,
            'hide_empty' => false,
            'name' => $text,
            'update_term_meta_cache' => false,
        ]);
        $named = is_array($named) ? $named : [];
        $name = static fn (WP_Term $t): string => html_entity_decode($t->name, ENT_QUOTES);
        $exact = array_values(array_filter($named, static fn (WP_Term $t): bool => $name($t) === $text));
        $folded = array_values(array_filter(
            $named,
            static fn (WP_Term $t): bool => mb_strtolower($name($t)) === mb_strtolower($text),
        ));
        $matches = [] !== $exact ? $exact : $folded;
        if (count($matches) > 1) {
            return [
                'code' => 'ambiguous_term',
                'message' => sprintf('More than one %s term is named "%s"', $taxonomy, $text),
            ];
        }
        if (1 === count($matches)) {
            return ['value' => $matches[0]->term_id];
        }
        if ('0' === $text) {
            return ['value' => 0];
        }
        if (1 === preg_match(self::ID, $text)) {
            $term = get_term((int) $text, $taxonomy);
            if ($term instanceof WP_Term) {
                return ['value' => $term->term_id];
            }
        }

        return [
            'code' => 'parent_not_found',
            'message' => sprintf('No %s term has the slug, name or ID "%s"', $taxonomy, $text),
        ];
    }

    /**
     * A role of this site that can't manage the site or its users (spec D10).
     *
     * @return Found
     */
    private static function role(string $text): array
    {
        $role = get_role($text);
        if (! $role instanceof WP_Role) {
            return ['code' => 'role_not_found', 'message' => sprintf('"%s" is not a role on this site', $text)];
        }
        $granted = array_map('strval', array_keys(array_filter($role->capabilities)));
        $network = array_filter($granted, static fn (string $c): bool => str_starts_with($c, self::REFUSED_PREFIX));
        foreach ([...self::REFUSED_CAPABILITIES, ...$network] as $capability) {
            if (in_array($capability, $granted, true)) {
                return [
                    'code' => 'role_not_allowed',
                    'message' => sprintf(
                        'The role "%s" can manage the site or its users (%s), so an import can\'t give it',
                        $text,
                        $capability,
                    ),
                ];
            }
        }

        return ['value' => $text];
    }
}
