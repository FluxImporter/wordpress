<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\FindExistingPostFilter;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Template;
use FluxImporter\Vendor\Jsonata\JsNumber;
use stdClass;
use WP_Error;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded

/**
 * Writes one mapped record into a post, a user or a term (spec S9-S12): finds the entry by its key within the target,
 * writes the core fields, meta (template-format.md §3 "Values written to meta"), `acf:` fields, prefixed fields and
 * terms, and stores the key, the owner and the fingerprints on the entry. What to write is `RecordPlanner`'s.
 */
final class RecordWriter
{
    /** @var array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null */
    private ?array $prefixes;

    /**
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null $prefixes
     */
    public function __construct(private readonly TermResolver $terms, ?array $prefixes = null)
    {
        $this->prefixes = $prefixes;
    }

    /**
     * Writes the record into `$existing` (null: a new entity), with the fingerprints of what it mapped (spec J8, J9).
     * `rules.mode` and the plan are the caller's (`RecordPlanner`); terms a taxonomy mapping may create are created
     * here.
     *
     * @param array<string, string> $fingerprints Mapping name => fingerprint, kept in `Fingerprints::META_KEY`.
     */
    public function write(
        Template $t,
        MappedRecord $mapped,
        ?int $existing,
        MapContext $ctx,
        array $fingerprints = []
    ): ImportResult {
        $warnings = [];
        $entity = $t->entity() ?? 'post';
        $hint = self::hint($t);
        $key = (string) $mapped->key;

        // Terms first: a record that names a term it can't find writes nothing.
        $termIds = [];
        foreach ($mapped->taxonomies as $taxonomy => $paths) {
            $taxonomy = (string) $taxonomy; // A numeric name such as "2024" is an integer key in PHP.
            if (null === $paths) {
                $termIds[$taxonomy] = [];
                continue;
            }
            $resolved = $this->terms->resolve($taxonomy, $paths, $t->taxonomies()[$taxonomy] ?? []);
            if (! isset($resolved['ids'])) {
                return ImportResult::failed(sprintf(
                    'taxonomies.%s: %s: %s',
                    $taxonomy,
                    (string) ($resolved['code'] ?? ''),
                    (string) ($resolved['message'] ?? ''),
                ), $warnings);
            }
            $termIds[$taxonomy] = $resolved['ids'];
        }

        $core = [];
        $extra = [];
        $prefixes = $this->prefixes();
        foreach ($mapped->fields as $field => $value) {
            $field = (string) $field;
            $parsed = FieldTarget::parse($field, $entity, $prefixes);
            if (! $parsed instanceof FieldTarget) {
                return ImportResult::failed(sprintf('%s: invalid_target: %s', $field, $parsed), $warnings);
            }
            if ('core' === $parsed->kind) {
                $core[$parsed->name] = $value;
            } else {
                $extra[] = [$parsed, $value];
            }
        }

        $written = match ($entity) {
            'user' => $this->writeUser($core, $mapped, $existing),
            'term' => $this->writeTerm($core, $mapped, $existing, $hint),
            default => $this->writePost($core, $mapped, $existing, $hint, $ctx, $key),
        };
        if (is_string($written)) {
            return ImportResult::failed($written, $warnings);
        }

        foreach ($extra as [$parsed, $value]) {
            $this->writeField($entity, $written, $parsed, $value);
        }
        update_metadata($entity, $written, Migrator::META_KEY, $key);
        $owner = $t->owner();
        if (null !== $owner) {
            update_metadata($entity, $written, Migrator::META_OWNER, $owner);
        }
        foreach ($termIds as $taxonomy => $ids) {
            $set = wp_set_object_terms($written, $ids, (string) $taxonomy, false);
            if ($set instanceof WP_Error) {
                $warnings[] = sprintf(
                    'taxonomies.%s: term_assignment_failed: %s',
                    $taxonomy,
                    $set->get_error_message(),
                );
            }
        }
        if ([] !== $fingerprints) {
            update_metadata($entity, $written, Fingerprints::META_KEY, $fingerprints);
        }

        return null === $existing
            ? ImportResult::created($written, $warnings)
            : ImportResult::updated($written, $warnings);
    }

    /**
     * The entity whose key is `$key` within the template's target, after the `find_existing_post` filter.
     */
    public function find(Template $t, string $key): ?int
    {
        $entity = $t->entity() ?? 'post';
        $hint = self::hint($t);
        $keyField = is_string($t->key()['from'] ?? null) ? (string) $t->key()['from'] : 'key';

        return FindExistingPostFilter::filter($this->lookup($entity, $hint, $key), $key, $keyField, $hint);
    }

    /**
     * The post type, the taxonomy, or `user`.
     */
    public static function hint(Template $t): string
    {
        $target = $t->target() ?? [];

        return match ($t->entity() ?? 'post') {
            'post' => (string) ($target['postType'] ?? 'post'),
            'term' => (string) ($target['taxonomy'] ?? ''),
            default => 'user',
        };
    }

    /**
     * The entry of `$entity` whose key is `$key`: within one post type, among users, or within one taxonomy.
     */
    private function lookup(string $entity, string $hint, string $key): ?int
    {
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the key lookup
        $ids = match ($entity) {
            'user' => get_users([
                'meta_key' => Migrator::META_KEY,
                'meta_value' => $key,
                'number' => 1,
                'fields' => 'ID',
            ]),
            'term' => '' === $hint ? [] : get_terms([
                'taxonomy' => $hint,
                'hide_empty' => false,
                'meta_key' => Migrator::META_KEY,
                'meta_value' => $key,
                'number' => 1,
                'fields' => 'ids',
            ]),
            default => get_posts([
                'post_type' => $hint,
                'post_status' => 'any',
                'meta_key' => Migrator::META_KEY,
                'meta_value' => $key,
                'posts_per_page' => 1,
                'fields' => 'ids',
                'no_found_rows' => true,
                'suppress_filters' => true,
            ]),
        };
        // phpcs:enable

        return is_array($ids) && [] !== $ids ? (int) $ids[0] : null;
    }

    /**
     * @param  array<string, mixed> $core
     * @return int|string The post id, or the error.
     */
    private function writePost(
        array $core,
        MappedRecord $mapped,
        ?int $existing,
        string $postType,
        MapContext $ctx,
        string $key
    ): int|string {
        /** @var array<string, mixed> $args What the template writes, so its keys are known only at run time. */
        $args = ['post_type' => $postType];
        foreach ($core as $name => $value) {
            if ('post_date' === $name) {
                $args += self::dates($value);
            } elseif (in_array($name, ['post_author', 'post_parent', 'menu_order'], true)) {
                $args[$name] = null === $value ? 0 : (int) $value;
            } else {
                $args[$name] = null === $value ? '' : self::text($value);
            }
        }
        if (null !== $mapped->slug) {
            $args['post_name'] = $mapped->slug;
        }
        $mappedStatus = isset($args['post_status']) && '' !== $args['post_status'];
        if (! $mappedStatus) {
            unset($args['post_status']);
            if ($mapped->hasPublishAt) {
                $args['post_status'] = 'publish';
                if (null !== $mapped->publishAt) {
                    $args += self::dates($mapped->publishAt);
                    $at = strtotime($mapped->publishAt);
                    $now = 0 === $ctx->nowMs ? time() : intdiv($ctx->nowMs, 1000);
                    if (false !== $at && $at > $now) {
                        $args['post_status'] = 'future';
                    }
                }
            } elseif (! $ctx->publish) {
                if (null === $existing) {
                    $args['post_status'] = 'draft';
                }
            } else {
                $args['post_status'] = 'publish';
            }
        }
        if (isset($args['post_date_gmt'])) {
            $args['edit_date'] = true;
        }
        if (null === $existing) {
            // The key goes in with the post, so a step killed during the insert finds it again (spec J10).
            $args += ['post_title' => '', 'post_content' => '', 'meta_input' => [Migrator::META_KEY => $key]];
            $result = wp_insert_post(wp_slash($args), true);
        } else {
            $args['ID'] = $existing;
            $result = wp_update_post(wp_slash($args), true);
        }
        if ($result instanceof WP_Error) {
            return 'post: write_failed: ' . $result->get_error_message();
        }

        return (int) $result > 0 ? (int) $result : 'post: write_failed: WordPress returned no post';
    }

    /**
     * @param  array<string, mixed> $core
     * @return int|string The user id, or the error.
     */
    private function writeUser(array $core, MappedRecord $mapped, ?int $existing): int|string
    {
        /** @var array<string, mixed> $args What the template writes, so its keys are known only at run time. */
        $args = [];
        foreach ($core as $name => $value) {
            $args[$name] = null === $value ? '' : self::text($value);
        }
        if (null !== $mapped->slug) {
            $args['user_nicename'] = $mapped->slug;
        }
        if ('' === ($args['user_pass'] ?? '')) {
            unset($args['user_pass']);
        }
        if (null === $existing) {
            if ('' === ($args['user_login'] ?? '')) {
                return 'user_login: required: A new user needs a user_login';
            }
            $args['user_pass'] ??= wp_generate_password(24);
            $result = wp_insert_user($args);
        } else {
            unset($args['user_login']);
            $args['ID'] = $existing;
            $result = wp_update_user($args);
        }
        if ($result instanceof WP_Error) {
            return 'user: write_failed: ' . $result->get_error_message();
        }

        return (int) $result;
    }

    /**
     * @param  array<string, mixed> $core
     * @return int|string The term id, or the error.
     */
    private function writeTerm(array $core, MappedRecord $mapped, ?int $existing, string $taxonomy): int|string
    {
        /** @var array<string, mixed> $args */
        $args = [];
        foreach (['description', 'parent'] as $name) {
            if (array_key_exists($name, $core)) {
                $args[$name] = 'parent' === $name ? (int) $core[$name] : self::text($core[$name] ?? '');
            }
        }
        if (null !== $mapped->slug) {
            $args['slug'] = $mapped->slug;
        }
        $name = array_key_exists('name', $core) && null !== $core['name'] ? self::text($core['name']) : '';
        if (null === $existing) {
            if ('' === $name) {
                return 'name: required: A new term needs a name';
            }
            $result = wp_insert_term($name, $taxonomy, $args);
        } else {
            if ('' !== $name) {
                $args['name'] = $name;
            }
            $result = wp_update_term($existing, $taxonomy, $args);
        }
        if ($result instanceof WP_Error) {
            return 'term: write_failed: ' . $result->get_error_message();
        }

        return (int) $result['term_id'];
    }

    private function writeField(string $entity, int $id, FieldTarget $target, mixed $value): void
    {
        if ('meta' === $target->kind) {
            $stored = self::metaValue($value);
            if (null === $stored) {
                delete_metadata($entity, $id, $target->name);
            } else {
                update_metadata($entity, $id, $target->name, wp_slash($stored));
            }
            return;
        }
        $native = self::plain($value);
        if ('acf' === $target->kind && function_exists('update_field')) {
            $object = match ($entity) {
                'user' => 'user_' . $id,
                'term' => 'term_' . $id,
                default => $id,
            };
            update_field($target->name, $native, $object);
            return;
        }
        $destination = $this->prefixes()[(string) $target->prefix] ?? null;
        $destination?->write($entity, $id, $target->name, $native);
    }

    /**
     * A converted value as meta stores it (template-format.md §3): text as written, a number as its JavaScript text,
     * a boolean "1" or "0", a list as a PHP list, a JSON object or array as a PHP array; null deletes the key.
     */
    public static function metaValue(mixed $value): mixed
    {
        if (null === $value) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return JsNumber::toString((float) $value);
        }
        if (is_string($value)) {
            return $value;
        }

        return self::plain($value);
    }

    /**
     * `post_date` from a UTC ISO time (a `date` mapping or `publishAt`), or from text WordPress reads as local time.
     *
     * @return array<string, string>
     */
    private static function dates(mixed $value): array
    {
        if (! is_string($value) || '' === $value) {
            return [];
        }
        if (1 === preg_match('/^[+-]?\d{4,6}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z$/D', $value)) {
            $at = strtotime($value);
            if (false !== $at) {
                $gmt = gmdate('Y-m-d H:i:s', $at);
                return ['post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt($gmt)];
            }
        }

        return ['post_date' => $value];
    }

    /**
     * A value as WordPress stores it in a text column: a boolean "1" or "0", a number as JavaScript writes it, JSON
     * for the rest.
     */
    public static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return JsNumber::toString((float) $value);
        }
        if (is_string($value)) {
            return $value;
        }

        return JsonValue::encode($value);
    }

    /**
     * A value in `JsonValue::decode` form as plain PHP: objects become associative arrays.
     */
    public static function plain(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return $value;
        }

        return array_map([self::class, 'plain'], $value);
    }

    /**
     * @return array<string, \FluxImporter\Destination\PrefixedFieldInterface>
     */
    private function prefixes(): array
    {
        $this->prefixes ??= DestinationRegistry::getInstance()->prefixes();

        return $this->prefixes;
    }
}

// phpcs:enable
