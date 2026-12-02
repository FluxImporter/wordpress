<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\Template;
use RuntimeException;
use WP_Error;
use WP_Post;
use WP_Term;
use WP_User;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

/**
 * What the journal keeps of an entity (spec R2, R5): its core fields, the raw stored values of every meta key the
 * template writes, and the term ids of every taxonomy it maps; their fingerprints; and putting them back (R7). A
 * user's password is never read.
 *
 * @phpstan-type Scope array{meta: list<string>, taxonomies: list<string>}
 * @phpstan-type Snapshot array{
 *     core: array<string, mixed>,
 *     meta: array<string, list<string>>,
 *     terms: array<string, list<int>>,
 *     modified?: string
 * }
 * @phpstan-type Change array{field: string, before: mixed, after: mixed}
 */
final class EntitySnapshot
{
    /** @var array<string, list<string>> The core fields journalled, by entity; never `user_pass`. */
    public const CORE = [
        'post' => [
            'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_date', 'post_date_gmt',
            'post_author', 'post_parent', 'menu_order',
        ],
        'user' => [
            'user_email', 'user_nicename', 'display_name', 'first_name', 'last_name', 'description', 'user_url',
            'roles',
        ],
        'term' => ['name', 'slug', 'description', 'parent'],
    ];

    /** The meta every imported entity carries: its key, its owner and its fingerprints. */
    public const OWN_META = [Migrator::META_KEY, Migrator::META_OWNER, Fingerprints::META_KEY];

    /** Core fields held as integers. */
    private const INTEGERS = ['post_author', 'post_parent', 'menu_order', 'parent'];

    /** The post fields whose text is put back exactly, past kses (as slice 6's kept text). */
    private const EXACT_TEXT = ['post_title', 'post_content', 'post_excerpt'];

    /**
     * The meta keys and taxonomies a template writes: its `meta:` targets, its `acf:` fields with their `_<field>`
     * reference keys, the importer's own keys, and the taxonomies it maps.
     *
     * @param  array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null $prefixes
     * @return Scope
     */
    public static function scope(Template $t, ?array $prefixes = null): array
    {
        $entity = $t->entity() ?? 'post';
        $prefixes ??= DestinationRegistry::getInstance()->prefixes();
        $meta = self::OWN_META;
        foreach (array_keys($t->fields()) as $field) {
            $parsed = FieldTarget::parse((string) $field, $entity, $prefixes);
            if (! $parsed instanceof FieldTarget) {
                continue;
            }
            if ('meta' === $parsed->kind) {
                $meta[] = $parsed->name;
            } elseif ('acf' === $parsed->kind) {
                $meta[] = $parsed->name;
                $meta[] = '_' . $parsed->name;
            }
        }
        $taxonomies = array_map('strval', array_keys($t->taxonomies()));

        return ['meta' => array_values(array_unique($meta)), 'taxonomies' => $taxonomies];
    }

    /**
     * The entity's journalled values now, or null when it is gone. A post also gives its `post_modified_gmt`.
     *
     * @param  Scope $scope
     * @return Snapshot|null
     */
    public static function read(string $entity, int $id, array $scope): ?array
    {
        $core = self::core($entity, $id);
        if (null === $core) {
            return null;
        }
        $snapshot = [
            'core' => $core['fields'],
            'meta' => self::meta($entity, $id, $scope['meta']),
            'terms' => [],
        ];
        foreach ($scope['taxonomies'] as $taxonomy) {
            $snapshot['terms'][$taxonomy] = self::termIds($id, $taxonomy);
        }
        if (null !== $core['modified']) {
            $snapshot['modified'] = $core['modified'];
        }

        return $snapshot;
    }

    /**
     * One fingerprint per part (`core.<field>`, `meta.<key>`, `terms.<taxonomy>`), and `modified` for a created post:
     * what tells an entity changed since. `_flux_importer_fp` is left out: a later unchanged run may refresh it.
     *
     * @param  Snapshot $snapshot
     * @return array<string, string>
     */
    public static function fingerprints(array $snapshot, bool $withModified = false): array
    {
        $parts = [];
        foreach ($snapshot['core'] as $field => $value) {
            $parts['core.' . $field] = $value;
        }
        foreach ($snapshot['meta'] as $key => $values) {
            if (Fingerprints::META_KEY !== $key) {
                $parts['meta.' . $key] = $values;
            }
        }
        foreach ($snapshot['terms'] as $taxonomy => $ids) {
            $parts['terms.' . $taxonomy] = $ids;
        }
        if ($withModified && isset($snapshot['modified'])) {
            $parts['modified'] = $snapshot['modified'];
        }

        return Fingerprints::of($parts);
    }

    /**
     * The parts of `$written` whose fingerprint `$now` doesn't share (`modified` too unless `$ignoreModified`).
     *
     * @param  array<string, string> $written
     * @param  array<string, string> $now
     * @return list<string>
     */
    public static function changedParts(array $written, array $now, bool $ignoreModified = false): array
    {
        $changed = [];
        foreach ($written as $part => $fingerprint) {
            if ($ignoreModified && 'modified' === $part) {
                continue;
            }
            if (($now[$part] ?? null) !== $fingerprint) {
                $changed[] = (string) $part;
            }
        }

        return $changed;
    }

    /**
     * What putting `$prior` back changes, for the record row and the hook: each part that differs, with the value now
     * (`before`) and the value put back (`after`). The importer's own meta isn't listed.
     *
     * @param  Snapshot $now
     * @param  Snapshot $prior
     * @return list<Change>
     */
    public static function changes(array $now, array $prior): array
    {
        $changes = [];
        foreach ($prior['core'] as $field => $value) {
            if (($now['core'][$field] ?? null) !== $value) {
                $changes[] = ['field' => (string) $field, 'before' => $now['core'][$field] ?? null, 'after' => $value];
            }
        }
        foreach ($prior['meta'] as $key => $values) {
            if (in_array($key, self::OWN_META, true) || ($now['meta'][$key] ?? []) === $values) {
                continue;
            }
            $changes[] = [
                'field' => 'meta:' . $key,
                'before' => self::shownMeta($now['meta'][$key] ?? []),
                'after' => self::shownMeta($values),
            ];
        }
        foreach ($prior['terms'] as $taxonomy => $ids) {
            if (($now['terms'][$taxonomy] ?? []) === $ids) {
                continue;
            }
            $changes[] = [
                'field' => 'taxonomies.' . $taxonomy,
                'before' => self::shownTerms($now['terms'][$taxonomy] ?? []),
                'after' => self::shownTerms($ids),
            ];
        }

        return $changes;
    }

    /**
     * Puts `$prior` back on the entity, given what it holds `$now`: the meta keys that differ, then the taxonomies,
     * then the core fields in one save. Returns the warnings (`rollback_link_missing`, `rollback_schedule_passed`).
     *
     * @param  Snapshot $now
     * @param  Snapshot $prior
     * @return list<array{field?: string, code: string, message: string}>
     * @throws RuntimeException When WordPress refuses the save.
     */
    public static function restore(string $entity, int $id, array $now, array $prior): array
    {
        $warnings = [];
        $type = 'user' === $entity ? 'user' : ('term' === $entity ? 'term' : 'post');
        foreach ($prior['meta'] as $key => $values) {
            if (($now['meta'][$key] ?? []) === $values) {
                continue;
            }
            delete_metadata($type, $id, (string) $key);
            foreach ($values as $raw) {
                // The raw value as the database held it: unserialised once, it is serialised again the same way.
                add_metadata($type, $id, (string) $key, wp_slash(maybe_unserialize($raw)));
            }
        }
        foreach ($prior['terms'] as $taxonomy => $ids) {
            if (($now['terms'][$taxonomy] ?? []) === $ids || ! taxonomy_exists((string) $taxonomy)) {
                continue;
            }
            $present = [];
            foreach ($ids as $termId) {
                if (get_term($termId, (string) $taxonomy) instanceof WP_Term) {
                    $present[] = $termId;
                    continue;
                }
                $warnings[] = [
                    'field' => 'taxonomies.' . $taxonomy,
                    'code' => 'rollback_link_missing',
                    'message' => sprintf('The term %d no longer exists, so it is left out', $termId),
                ];
            }
            $set = wp_set_object_terms($id, $present, (string) $taxonomy, false);
            if ($set instanceof WP_Error) {
                throw new RuntimeException('taxonomies.' . $taxonomy . ': ' . $set->get_error_message());
            }
        }
        $core = array_filter(
            $prior['core'],
            static fn (mixed $value, string $field): bool => ($now['core'][$field] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        );
        if ([] === $core) {
            return $warnings;
        }
        if ('user' === $entity) {
            self::restoreUser($id, $prior['core']);
        } elseif ('term' === $entity) {
            self::restoreTerm($id, $prior['core']);
        } else {
            $warnings = array_merge($warnings, self::restorePost($id, $prior['core']));
        }

        return $warnings;
    }

    /**
     * @return array{fields: array<string, mixed>, modified: ?string}|null
     */
    private static function core(string $entity, int $id): ?array
    {
        if ('user' === $entity) {
            $user = get_userdata($id);
            if (! $user instanceof WP_User) {
                return null;
            }
            $fields = [];
            foreach (self::CORE['user'] as $field) {
                $fields[$field] = 'roles' === $field ? array_values($user->roles) : (string) $user->get($field);
            }
            return ['fields' => $fields, 'modified' => null];
        }
        if ('term' === $entity) {
            $term = get_term($id);
            if (! $term instanceof WP_Term) {
                return null;
            }
            return ['fields' => [
                'name' => $term->name,
                'slug' => $term->slug,
                'description' => $term->description,
                'parent' => $term->parent,
            ], 'modified' => null];
        }
        clean_post_cache($id);
        $post = get_post($id);
        if (! $post instanceof WP_Post) {
            return null;
        }
        $fields = [];
        foreach (self::CORE['post'] as $field) {
            $value = $post->{$field};
            $fields[$field] = in_array($field, self::INTEGERS, true) ? (int) $value : (string) $value;
        }

        return ['fields' => $fields, 'modified' => (string) $post->post_modified_gmt];
    }

    /**
     * The raw stored values of each key, oldest first; a key with none has an empty list.
     *
     * @param  list<string> $keys
     * @return array<string, list<string>>
     */
    private static function meta(string $entity, int $id, array $keys): array
    {
        global $wpdb;
        $type = 'user' === $entity ? 'user' : ('term' === $entity ? 'term' : 'post');
        $table = _get_meta_table($type);
        $out = array_fill_keys($keys, []);
        if (false === $table || [] === $keys) {
            return $out;
        }
        $column = $type . '_id';
        $idColumn = 'user' === $type ? 'umeta_id' : 'meta_id';
        $in = implode(', ', array_fill(0, count($keys), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread keys.
        $sql = $wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$table} WHERE {$column} = %d AND meta_key IN ({$in})"
            . " ORDER BY {$idColumn}",
            $id,
            ...$keys,
        );
        $rows = $wpdb->get_results((string) $sql, ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(string) $row['meta_key']][] = (string) $row['meta_value'];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private static function termIds(int $id, string $taxonomy): array
    {
        if (! taxonomy_exists($taxonomy)) {
            return [];
        }
        $ids = wp_get_object_terms($id, $taxonomy, ['fields' => 'ids', 'update_term_meta_cache' => false]);
        if (! is_array($ids)) {
            return [];
        }
        $ids = array_map('intval', $ids);
        sort($ids);

        return $ids;
    }

    /**
     * @param  array<string, mixed> $core
     * @return list<array{field?: string, code: string, message: string}>
     * @throws RuntimeException When WordPress refuses the save.
     */
    private static function restorePost(int $id, array $core): array
    {
        $warnings = [];
        $args = ['ID' => $id, 'edit_date' => true];
        foreach ($core as $field => $value) {
            $args[$field] = $value;
        }
        $gmt = (string) ($core['post_date_gmt'] ?? '');
        if ('future' === ($core['post_status'] ?? null) && strtotime($gmt . ' UTC') <= time()) {
            $args['post_status'] = 'draft';
            $warnings[] = [
                'field' => 'post_status',
                'code' => 'rollback_schedule_passed',
                'message' => sprintf('It was scheduled for %s UTC, which has passed; it is left as a draft', $gmt),
            ];
        }
        $exact = [];
        foreach (self::EXACT_TEXT as $field) {
            if (array_key_exists($field, $core)) {
                $exact[$field] = wp_slash((string) $core[$field]);
            }
        }
        // The text comes back as it was, past kses, for this post's save only (as slice 6's kept text).
        $keep = static function (array $data, array $postarr) use ($id, $exact, &$keep): array {
            if ((int) ($postarr['ID'] ?? 0) !== $id) {
                return $data;
            }
            remove_filter('wp_insert_post_data', $keep, PHP_INT_MAX);

            return array_merge($data, $exact);
        };
        add_filter('wp_insert_post_data', $keep, PHP_INT_MAX, 2);
        try {
            $result = wp_update_post(wp_slash($args), true);
        } finally {
            remove_filter('wp_insert_post_data', $keep, PHP_INT_MAX);
        }
        if ($result instanceof WP_Error) {
            throw new RuntimeException('post: ' . $result->get_error_message());
        }

        return $warnings;
    }

    /**
     * A user's fields and roles, never the password, and no email-changed or password-changed notice.
     *
     * @param  array<string, mixed> $core
     * @throws RuntimeException When WordPress refuses the save.
     */
    private static function restoreUser(int $id, array $core): void
    {
        $args = ['ID' => $id];
        foreach ($core as $field => $value) {
            if ('roles' !== $field) {
                $args[$field] = $value;
            }
        }
        add_filter('send_email_change_email', '__return_false', PHP_INT_MAX);
        add_filter('send_password_change_email', '__return_false', PHP_INT_MAX);
        try {
            $result = wp_update_user(wp_slash($args));
        } finally {
            remove_filter('send_email_change_email', '__return_false', PHP_INT_MAX);
            remove_filter('send_password_change_email', '__return_false', PHP_INT_MAX);
        }
        if ($result instanceof WP_Error) {
            throw new RuntimeException('user: ' . $result->get_error_message());
        }
        $roles = is_array($core['roles'] ?? null) ? array_values(array_map('strval', $core['roles'])) : null;
        $user = new WP_User($id);
        if (null !== $roles && array_values($user->roles) !== $roles) {
            $user->set_role('');
            foreach ($roles as $role) {
                $user->add_role($role);
            }
        }
        clean_user_cache($id);
    }

    /**
     * @param  array<string, mixed> $core
     * @throws RuntimeException When the term is gone or WordPress refuses the save.
     */
    private static function restoreTerm(int $id, array $core): void
    {
        $term = get_term($id);
        if (! $term instanceof WP_Term) {
            throw new RuntimeException('term: the term is gone');
        }
        $result = wp_update_term($id, $term->taxonomy, wp_slash([
            'name' => (string) ($core['name'] ?? $term->name),
            'slug' => (string) ($core['slug'] ?? $term->slug),
            'description' => (string) ($core['description'] ?? $term->description),
            'parent' => (int) ($core['parent'] ?? $term->parent),
        ]));
        if ($result instanceof WP_Error) {
            throw new RuntimeException('term: ' . $result->get_error_message());
        }
    }

    /**
     * A meta key's values as a change shows them: none, the one value, or the list.
     *
     * @param list<string> $values
     */
    private static function shownMeta(array $values): mixed
    {
        $plain = array_map(static fn (string $raw): mixed => maybe_unserialize($raw), $values);

        return match (count($plain)) {
            0 => null,
            1 => $plain[0],
            default => $plain,
        };
    }

    /**
     * Term ids as a change shows them: their names.
     *
     * @param  list<int> $ids
     * @return list<string>|null
     */
    private static function shownTerms(array $ids): ?array
    {
        if ([] === $ids) {
            return null;
        }

        return array_map(static function (int $termId): string {
            $term = get_term($termId);
            return $term instanceof WP_Term ? html_entity_decode($term->name, ENT_QUOTES) : '#' . $termId;
        }, $ids);
    }
}
