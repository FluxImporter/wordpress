<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\FindExistingPostFilter;
use FluxImporter\Destination\JournaledFieldInterface;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Fingerprints;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\PublishedAt;
use FluxImporter\Template\Template;
use FluxImporter\Template\WordPressSite;
use FluxImporter\Vendor\Jsonata\JsNumber;
use stdClass;
use WP_Error;
use WP_User;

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
     * An update given `$only` (the mapping names the plan found changed, Ruling 28) sends WordPress only those:
     * taxonomies that didn't change keep their terms, nothing core is saved when no core field changed, and the post
     * fields it doesn't send keep their stored text through `wp_update_post()` instead of going through kses again. A
     * `user_pass` is never given to `wp_update_user()`: an import sets a password on a new user only. A user record
     * the user running the import may not write (`UserPermissions`) fails, and the HTML a feed sends is sanitised
     * (`ImportedHtml`).
     *
     * @param array<string, string> $fingerprints Mapping name => fingerprint, kept in `Fingerprints::META_KEY`.
     * @param list<string>|null     $only         The mapping names to write to `$existing`; null writes them all.
     */
    public function write(
        Template $t,
        MappedRecord $mapped,
        ?int $existing,
        MapContext $ctx,
        array $fingerprints = [],
        ?array $only = null
    ): ImportResult {
        $warnings = [];
        $only = null === $existing ? null : $only;
        $sends = static fn (string $name): bool => null === $only || in_array($name, $only, true);
        $entity = $t->entity() ?? 'post';
        $hint = self::hint($t);
        $key = (string) $mapped->key;

        // Terms first: a record that names a term it can't find writes nothing.
        $termIds = [];
        foreach ($mapped->taxonomies as $taxonomy => $paths) {
            $taxonomy = (string) $taxonomy; // A numeric name such as "2024" is an integer key in PHP.
            if (! $sends('taxonomies.' . $taxonomy)) {
                continue;
            }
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
        $thumbnail = false;
        $prefixes = $this->prefixes();
        $keepStatus = false;
        foreach ($mapped->fields as $field => $value) {
            $field = (string) $field;
            $parsed = FieldTarget::parse($field, $entity, $prefixes);
            $type = $t->fields()[$field]['type'] ?? null;
            if (('image' === $type || 'file' === $type) && $sends($field)) {
                // An attachment id (parity slice 9, spec I2): the URL was resolved before the write.
                $value = null === $value ? null : ($mapped->media[$field] ?? null);
                if (! is_int($value) && null !== $value) {
                    $pending = sprintf('%s: media_pending: The file was not stored yet', $field);
                    return ImportResult::failed($pending, $warnings);
                }
                if ($parsed instanceof FieldTarget && 'core' === $parsed->kind && 'post_thumbnail' === $parsed->name) {
                    $thumbnail = ['id' => $value];
                    continue;
                }
            }
            if (! $sends($field)) {
                // A mapped status the update doesn't send is unchanged: it stays, and `publish` doesn't replace it.
                $keepStatus = $keepStatus || ($parsed instanceof FieldTarget && 'core' === $parsed->kind
                    && 'post_status' === $parsed->name && null !== $value && '' !== self::text($value));
                continue;
            }
            if (! $parsed instanceof FieldTarget) {
                return ImportResult::failed(sprintf('%s: invalid_target: %s', $field, $parsed), $warnings);
            }
            // Rulings 59, 60: never, even for a stored template that predates the check; nothing is written.
            $keyProblem = FieldTarget::metaKeyProblem($entity, $parsed, [WordPressSite::class, 'capabilityMeta']);
            $destination = 'prefix' === $parsed->kind ? ($prefixes[(string) $parsed->prefix] ?? null) : null;
            if (null === $keyProblem && 'user' === $entity && $destination instanceof JournaledFieldInterface) {
                // The meta keys a destination says it stores are judged too.
                foreach ($destination->metaKeys($entity, $parsed->name) as $metaKey) {
                    $keyProblem ??= FieldTarget::metaKeyProblem(
                        $entity,
                        FieldTarget::meta((string) $metaKey),
                        [WordPressSite::class, 'capabilityMeta'],
                    );
                }
            }
            if (null !== $keyProblem) {
                return ImportResult::failed(
                    sprintf('%s: %s: %s', $field, $keyProblem['code'], $keyProblem['message']),
                    $warnings,
                );
            }
            if ('core' === $parsed->kind) {
                $core[$parsed->name] = $value;
            } else {
                $extra[] = [$parsed, $value];
            }
        }

        // A new entity gets its key (and owner) as it is inserted, so a step killed straight after finds it again
        // (spec J10). The owner is stamped only then (parity slice 8, spec M5): an update never stamps it.
        $keys = [Migrator::META_KEY => $key];
        $owner = $t->owner();
        if (null !== $owner && null === $existing) {
            $keys[Migrator::META_OWNER] = $owner;
        }
        if ('user' === $entity) {
            // Checked again as it is written: the user running this step may not be the one the plan ran as.
            $denied = UserPermissions::failure($existing, $core);
            if (null !== $denied) {
                return ImportResult::failed($denied, $warnings);
            }
        }
        $added = false;
        if (null !== $existing && self::offSite($entity, $existing)) {
            // A network user this site's rollback took off it (Rulings 50, 51): back on it, with the mapped role.
            $role = is_scalar($core['role'] ?? null) && '' !== self::text($core['role'])
                ? self::text($core['role'])
                : (string) get_option('default_role', 'subscriber');
            $result = add_user_to_blog(get_current_blog_id(), $existing, $role);
            if ($result instanceof WP_Error) {
                return ImportResult::failed('user: write_failed: ' . $result->get_error_message(), $warnings);
            }
            $added = true;
        }
        $sendSlug = null !== $mapped->slug && $sends('slug');
        $sendDate = $mapped->hasPublishAt && $sends('publishAt');
        $sendPublished = $mapped->hasPublishedAt && null !== $mapped->publishedAt && $sends('publishedAt');
        if (null !== $existing && null !== $only && [] === $core && ! $sendSlug && ! $sendDate && ! $sendPublished) {
            // Nothing the entity's own row holds changed: it isn't saved again.
            $written = $existing;
        } else {
            $send = $mapped;
            if (! $sendSlug || ! $sendDate || ! $sendPublished) {
                $send = clone $mapped;
                $send->slug = $sendSlug ? $mapped->slug : null;
                $send->hasPublishAt = $sendDate;
                $send->publishAt = $sendDate ? $mapped->publishAt : null;
                $send->hasPublishedAt = $sendPublished;
                $send->publishedAt = $sendPublished ? $mapped->publishedAt : null;
            }
            $dropped = false;
            $written = match ($entity) {
                'user' => $this->writeUser($core, $send, $existing, $keys),
                'term' => $this->writeTerm($core, $send, $existing, $hint, $keys),
                default => $this->writePost(
                    $core,
                    $send,
                    $existing,
                    $hint,
                    $ctx,
                    $keys,
                    null !== $only,
                    $keepStatus,
                    $dropped,
                    // D15: a record publishedAt dates takes no date from a publishAt that doesn't schedule it, even
                    // when this update doesn't send publishedAt (review I1).
                    $mapped->hasPublishedAt && null !== $mapped->publishedAt,
                ),
            };
            if ($dropped) {
                $warnings[] = 'publishedAt: ' . PublishedAt::SCHEDULED_CODE . ': ' . PublishedAt::SCHEDULED_MESSAGE;
                // Not written, so the fingerprint it has stays.
                $stored = null === $existing ? null : get_post_meta($existing, Fingerprints::META_KEY, true);
                if (is_array($stored) && is_string($stored['publishedAt'] ?? null)) {
                    $fingerprints['publishedAt'] = $stored['publishedAt'];
                } else {
                    unset($fingerprints['publishedAt']);
                }
            }
        }
        if (is_string($written)) {
            if ($added && null !== $existing) {
                // The update failed: the user leaves the site again, as they were.
                remove_user_from_blog($existing, get_current_blog_id());
            }
            return ImportResult::failed($written, $warnings);
        }

        foreach ($extra as [$parsed, $value]) {
            $this->writeField($entity, $written, $parsed, $value);
        }
        if (false !== $thumbnail) {
            // The featured image (template-format.md §3): an empty value removes it.
            if (null === $thumbnail['id']) {
                delete_post_thumbnail($written);
            } elseif (
                ! set_post_thumbnail($written, $thumbnail['id'])
                && (int) get_post_thumbnail_id($written) !== $thumbnail['id']
            ) {
                $warnings[] = sprintf(
                    'post_thumbnail: thumbnail_not_set: Attachment %d could not be set',
                    $thumbnail['id'],
                );
            }
        }
        foreach ($keys as $name => $value) {
            update_metadata($entity, $written, $name, wp_slash($value));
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
     *
     * With `$network`, on a multisite network a user who isn't a member of this site is found as well (Ruling 50), but
     * only with this site's own proof (Ruling 51): this site's import, under a template with the same owner, created
     * the user with the key, and this site's rollback of it took them away (Ruling 49). The import then adds them back
     * to the site (`write()`). An owner string alone proves nothing (a template's author picks it, and a clone or an
     * export shares it), and a user's account is the whole network's: another site's user is never taken, and the
     * import fails on the existing login as before.
     */
    public function find(Template $t, string $key, bool $network = false): ?int
    {
        $entity = $t->entity() ?? 'post';
        $hint = self::hint($t);
        $keyField = is_string($t->key()['from'] ?? null) ? (string) $t->key()['from'] : 'key';
        $found = $this->lookup($entity, $hint, $key);
        if (null === $found && $network && 'user' === $entity && is_multisite() && null !== $t->owner()) {
            $found = self::networkUser($key, $t->owner());
        }

        return FindExistingPostFilter::filter($found, $key, $keyField, $hint);
    }

    /**
     * True for a user on a multisite network who isn't a member of this site: `write()` adds them to it.
     */
    public static function offSite(string $entity, int $id): bool
    {
        return 'user' === $entity && is_multisite() && ! is_user_member_of_blog($id);
    }

    /**
     * The post of the template's type in the Trash whose key is `$key` (parity slice 8, spec M18), or null. Asked only
     * when `find()` found none.
     */
    public function trashed(Template $t, string $key): ?int
    {
        if ('post' !== ($t->entity() ?? 'post')) {
            return null;
        }
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the key lookup
        $ids = get_posts([
            'post_type' => self::hint($t),
            'post_status' => 'trash',
            'meta_key' => Migrator::META_KEY,
            'meta_value' => $key,
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            // Looked up by the entry's own key, so other plugins' query filters must not hide or add rows.
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
            'suppress_filters' => true,
        ]);
        // phpcs:enable

        return [] !== $ids ? (int) $ids[0] : null;
    }

    /**
     * Sets a post's status alone (the missing phase's unpublish, spec M13): its text is kept as it is stored, past
     * kses, as an update that doesn't send it keeps it. Null once set; the error otherwise.
     */
    public static function setStatus(int $id, string $status): ?string
    {
        $args = ['ID' => $id, 'post_status' => $status];
        $kept = self::keepStored($id, $args);
        try {
            $result = wp_update_post(wp_slash($args), true);
        } finally {
            remove_filter('wp_insert_post_data', $kept, PHP_INT_MAX);
        }
        if ($result instanceof WP_Error) {
            return $result->get_error_message();
        }

        return (int) $result > 0 ? null : 'WordPress returned no post';
    }

    /**
     * The user or term a killed write inserted before it could keep the record's key (spec J10): the user with the
     * record's `user_login`, or the term with its slug or name in the template's taxonomy, when it has no key and its
     * id is above `$after` (the write's `writeAfter`); a user also registered from `$at` (when that write began) to the
     * end of its step. When such an entity exists but isn't the write's own, the refusal's code
     * (`PREDATES_WRITE`, `NOT_FROM_WRITE`); null when there is none. Posts get their key with the insert, so none is
     * adopted.
     */
    public function adopt(Template $t, MappedRecord $mapped, ?int $after, ?int $at = null): int|string|null
    {
        $entity = $t->entity() ?? 'post';
        $found = null;
        $registered = null;
        if ('user' === $entity) {
            $login = $mapped->fields['user_login'] ?? null;
            $user = is_string($login) && '' !== $login ? get_user_by('login', $login) : false;
            $found = $user instanceof WP_User ? $user->ID : null;
            $registered = $user instanceof WP_User ? strtotime($user->user_registered . ' UTC') : null;
        } elseif ('term' === $entity) {
            $name = $mapped->slug ?? $mapped->fields['name'] ?? null;
            $term = is_string($name) && '' !== $name ? term_exists($name, self::hint($t)) : null;
            $found = is_array($term) ? (int) $term['term_id'] : null;
        }
        if (null === $found || '' !== (string) get_metadata($entity, $found, Migrator::META_KEY, true)) {
            return null;
        }

        // Only an entity the cut-off write itself created: never one that was there before, such as the site's admin.
        if (null === $after || $found <= $after) {
            return self::PREDATES_WRITE;
        }
        // A user is also bounded by time: registered no sooner than the write began, and within the step that began it
        // (its budget and the lease's grace), so a later sign-up with the feed's login isn't taken over (Ruling 29).
        if (null !== $registered) {
            $window = (int) ceil(StepBudget::seconds()) + JobRunner::LEASE_GRACE_SECONDS;
            if (null === $at || false === $registered || $registered < $at || $registered > $at + $window) {
                return self::NOT_FROM_WRITE;
            }
        }

        return $found;
    }

    /** `adopt()`'s refusal of a match that existed before the write began. */
    public const PREDATES_WRITE = 'entity_predates_write';

    /** `adopt()`'s refusal of a user registered outside the write's step, such as a later sign-up. */
    public const NOT_FROM_WRITE = 'entity_not_from_write';

    /**
     * The highest user or term id now, kept on a create's `writing` row so a repair adopts only what that write made;
     * null for posts, which get their key with the insert.
     */
    public function watermark(Template $t): ?int
    {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the highest id now, never cached
        return match ($t->entity() ?? 'post') {
            'user' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->users}"),
            'term' => (int) $wpdb->get_var("SELECT MAX(term_id) FROM {$wpdb->terms}"),
            default => null,
        };
        // phpcs:enable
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
     * The network's user with the key and owner `$owner` who isn't a member of this site and whom this site's own
     * records show its import created and its rollback took away (Ruling 51), or null.
     */
    private static function networkUser(string $key, string $owner): ?int
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the key lookup
        $ids = get_users([
            'blog_id' => 0,
            'meta_query' => [
                'relation' => 'AND',
                ['key' => Migrator::META_KEY, 'value' => $key],
                ['key' => Migrator::META_OWNER, 'value' => $owner],
            ],
            'number' => 10,
            'fields' => 'ID',
        ]);
        // phpcs:enable
        $records = new RecordRepository($wpdb);
        foreach ($ids as $id) {
            $id = (int) $id;
            if (is_user_member_of_blog($id)) {
                continue;
            }
            foreach ($records->removedUserTemplates($id, $key) as $json) {
                $template = json_decode($json, true);
                $rules = is_array($template) && is_array($template['rules'] ?? null) ? $template['rules'] : [];
                if ($owner === ($rules['owner'] ?? null)) {
                    return $id;
                }
            }
        }

        return null;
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
                // Looked up by the entry's own key, so other plugins' query filters must not hide or add rows.
                // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
                'suppress_filters' => true,
            ]),
        };
        // phpcs:enable

        return is_array($ids) && [] !== $ids ? (int) $ids[0] : null;
    }

    /**
     * @param  array<string, mixed>  $core
     * @param  array<string, string> $keys The key and owner meta a new post is inserted with.
     * @return int|string The post id, or the error.
     */
    private function writePost(
        array $core,
        MappedRecord $mapped,
        ?int $existing,
        string $postType,
        MapContext $ctx,
        array $keys,
        bool $partial = false,
        bool $keepStatus = false,
        bool &$dropped = false,
        bool $dated = false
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
        // A status the template maps that hasn't changed isn't sent: the post keeps it (Ruling 29).
        if (! $mappedStatus) {
            unset($args['post_status']);
        }
        if (! $mappedStatus && ! $keepStatus) {
            if ($mapped->hasPublishAt) {
                $args['post_status'] = 'publish';
                if (null !== $mapped->publishAt) {
                    $at = strtotime($mapped->publishAt);
                    $now = 0 === $ctx->nowMs ? time() : intdiv($ctx->nowMs, 1000);
                    $schedules = false !== $at && $at > $now;
                    if ($schedules || ! $dated) {
                        // A past time backdates the post, unless the published date dates it (D15).
                        $args += self::dates($mapped->publishAt);
                    }
                    if ($schedules) {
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
        if ($mapped->hasPublishedAt && null !== $mapped->publishedAt) {
            // D15: a post publishAt schedules takes the schedule as its date. Otherwise the published date replaces
            // the one publishAt's past time added (template-format.md §11.3); the status is left as decided.
            $status = $args['post_status'] ?? null;
            $rescheduled = $mapped->hasPublishAt && 'future' === $status;
            // A scheduled post the write leaves scheduled keeps its date, its schedule (§11.3).
            $dropped = ! $rescheduled && null !== $existing && (null === $status || 'future' === $status)
                && self::scheduledAhead($existing);
            if (! $rescheduled && ! $dropped) {
                $args = array_merge($args, self::dates($mapped->publishedAt));
            }
        }
        if (isset($args['post_date_gmt'])) {
            $args['edit_date'] = true;
        }
        $args = ImportedHtml::postArgs($args);
        if (null === $existing) {
            $args += ['post_title' => '', 'post_content' => '', 'meta_input' => $keys];
            $result = wp_insert_post(wp_slash($args), true);
        } else {
            $args['ID'] = $existing;
            $kept = $partial ? self::keepStored($existing, $args) : null;
            try {
                $result = wp_update_post(wp_slash($args), true);
            } finally {
                if (null !== $kept) {
                    remove_filter('wp_insert_post_data', $kept, PHP_INT_MAX);
                }
            }
        }
        if ($result instanceof WP_Error) {
            return 'post: write_failed: ' . $result->get_error_message();
        }

        return (int) $result > 0 ? (int) $result : 'post: write_failed: WordPress returned no post';
    }

    /**
     * `wp_update_post()` saves the whole post again, so the text fields an update doesn't send would go through kses
     * again (and lose what the author who imported them was allowed, such as an iframe). A `wp_insert_post_data`
     * filter puts their stored text back, for this post's save only and once (Ruling 29): another post saved during
     * the update, from `save_post` say, keeps its own.
     *
     * @param  array<string, mixed> $args What the update sends.
     * @return callable The filter added, to remove once the update is done.
     */
    private static function keepStored(int $id, array $args): callable
    {
        $stored = [];
        foreach (['post_title', 'post_content', 'post_excerpt', 'post_content_filtered'] as $field) {
            if (array_key_exists($field, $args)) {
                continue;
            }
            $value = get_post_field($field, $id, 'raw');
            // The filter sees the data slashed, as `wp_insert_post()` unslashes it after.
            $stored[$field] = wp_slash(is_string($value) ? $value : '');
        }
        $keep = static function (array $data, array $postarr) use ($id, $stored, &$keep): array {
            if ((int) ($postarr['ID'] ?? 0) !== $id) {
                return $data;
            }
            remove_filter('wp_insert_post_data', $keep, PHP_INT_MAX);

            return array_merge($data, $stored);
        };
        add_filter('wp_insert_post_data', $keep, PHP_INT_MAX, 2);

        return $keep;
    }

    /**
     * @param  array<string, mixed>  $core
     * @param  array<string, string> $keys The key and owner meta a new user is inserted with.
     * @return int|string The user id, or the error.
     */
    private function writeUser(array $core, MappedRecord $mapped, ?int $existing, array $keys): int|string
    {
        /** @var array<string, mixed> $args What the template writes, so its keys are known only at run time. */
        $args = [];
        foreach ($core as $name => $value) {
            $args[$name] = null === $value ? '' : self::text($value);
        }
        if (isset($args['description']) && is_string($args['description'])) {
            $args['description'] = ImportedHtml::content($args['description']);
        }
        if (null !== $mapped->slug) {
            $args['user_nicename'] = $mapped->slug;
        }
        if (null !== $existing && '' === ($args['role'] ?? null)) {
            // A blank role cell leaves an existing user's roles as they are: `wp_update_user()` would take them all.
            unset($args['role']);
        }
        if ('' === ($args['user_pass'] ?? '') || null !== $existing) {
            // A password is set only on a new user (WordPress.org review, round 1): an import never changes one.
            unset($args['user_pass']);
        }
        if (null === $existing) {
            if ('' === ($args['user_login'] ?? '')) {
                return 'user_login: required: A new user needs a user_login';
            }
            $args['user_pass'] ??= wp_generate_password(24);
            $args['meta_input'] = wp_slash($keys);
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
     * @param  array<string, mixed>  $core
     * @param  array<string, string> $keys The key and owner meta a new term is given as it is inserted.
     * @return int|string The term id, or the error.
     */
    private function writeTerm(
        array $core,
        MappedRecord $mapped,
        ?int $existing,
        string $taxonomy,
        array $keys
    ): int|string {
        /** @var array<string, mixed> $args */
        $args = [];
        foreach (['description', 'parent'] as $name) {
            if (array_key_exists($name, $core)) {
                $args[$name] = 'parent' === $name
                    ? (int) $core[$name]
                    : ImportedHtml::content(self::text($core[$name] ?? ''));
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
            // wp_insert_term() takes no meta: the key goes in the first thing WordPress runs once the term exists.
            $keep = static function (int $termId, int $ttId, string $inserted) use ($taxonomy, $keys): void {
                if ($inserted === $taxonomy) {
                    foreach ($keys as $meta => $value) {
                        update_term_meta($termId, $meta, wp_slash($value));
                    }
                }
            };
            add_action('create_term', $keep, PHP_INT_MIN, 3);
            try {
                $result = wp_insert_term($name, $taxonomy, $args);
            } finally {
                remove_action('create_term', $keep, PHP_INT_MIN);
            }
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
     * Whether the post is `future` with its date a minute or more ahead, so a write that leaves its status `future`
     * leaves it scheduled (WordPress publishes a `future` post whose date is less than a minute ahead).
     */
    public static function scheduledAhead(int $id): bool
    {
        $post = get_post($id);

        return $post instanceof \WP_Post && 'future' === $post->post_status && self::dateAhead($id);
    }

    /**
     * Whether the post's date is a minute or more ahead, so WordPress keeps (or makes) it `future`: `wp_insert_post()`
     * publishes a `future` post whose date is nearer, as its cron does once the date comes, and schedules a `publish`
     * one whose date is ahead.
     */
    public static function dateAhead(int $id): bool
    {
        $post = get_post($id);
        $at = $post instanceof \WP_Post ? strtotime($post->post_date_gmt . ' UTC') : false;

        return false !== $at && $at - time() >= MINUTE_IN_SECONDS;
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
