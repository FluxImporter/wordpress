<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Template;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * What a mapped record would do (spec J8, J9; EmDash's `planRecord`): find its entity by key, apply `rules.mode`,
 * then `create`, `update` with the changed fields, or `unchanged`. A mapping name whose fingerprint equals the one
 * the entity keeps is unchanged; any other compares the entity's value with what the mapping would write
 * (`Diff::same`). Nothing is written, and no term is created.
 *
 * @phpstan-type Change array{field: string, before: mixed, after: mixed}
 * @phpstan-type Issue array{field?: string, code: string, message: string}
 * @phpstan-type Decision array{
 *     action: string,
 *     entityId: ?int,
 *     changes: list<Change>,
 *     warnings: list<Issue>,
 *     errors: list<Issue>,
 *     fingerprints: array<string, string>,
 *     refresh: bool,
 *     adopted: bool
 * }
 */
final class RecordPlanner
{
    /**
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface>|null $prefixes The registry's by default.
     */
    public function __construct(
        private readonly RecordWriter $writer,
        private readonly TermResolver $terms,
        private readonly ?array $prefixes = null
    ) {
    }

    /** What the plan, the record rows and the hooks show for a mapped `user_pass`: never the password itself. */
    public const PASSWORD_SET = '[set]';

    /**
     * `$prior` is the record's own row from an earlier step: one still `writing` was killed mid-write, so the entity
     * it was writing is its own and `rules.mode: "create"` doesn't skip it (EmDash's `modeSkip`). A user or term such
     * a write inserted before it kept the key is adopted (`RecordWriter::adopt`), but only one created after that write
     * began (a user also within that write's step); any other fails the record with `adopt()`'s refusal code.
     *
     * A mapped `user_pass` is write-only (Ruling 28): it is not fingerprinted and shows as `PASSWORD_SET`. A new user
     * gets it; an existing one only when `rules.updateFields` names `user_pass` and it isn't already the password.
     *
     * @return Decision
     */
    public function decide(Template $t, MappedRecord $mapped, ?RecordRow $prior = null): array
    {
        $entity = $t->entity() ?? 'post';
        $key = (string) $mapped->key;
        $existing = $this->writer->find($t, $key);
        $writing = null !== $prior && RecordRow::WRITING === $prior->status;
        $adopted = false;
        $refused = null;
        if (null === $existing && $writing && 'create' === $prior->action) {
            $found = $this->writer->adopt($t, $mapped, $prior->writeAfter, $prior->writeAt);
            $refused = is_string($found) ? $found : null;
            $existing = is_int($found) ? $found : null;
            $adopted = null !== $existing;
        }
        $own = $writing || (null !== $prior && null !== $existing && $prior->entityId === $existing);
        $mode = (string) ($t->rules()['mode'] ?? 'upsert');
        $values = self::mappedValues($t, $mapped);
        $password = null;
        if ('user' === $entity && array_key_exists('user_pass', $values)) {
            // Any type the template gives it is a password all the same (Ruling 29): read as text.
            $raw = $values['user_pass'];
            $password = is_scalar($raw) && '' !== RecordWriter::text($raw) ? RecordWriter::text($raw) : null;
            unset($values['user_pass']);
        }
        $fingerprints = Fingerprints::of(self::canonical($values));
        $decision = [
            'action' => 'unchanged',
            'entityId' => $existing,
            'changes' => [],
            'warnings' => [],
            'errors' => [],
            'fingerprints' => $fingerprints,
            'refresh' => false,
            'adopted' => $adopted,
        ];
        if (null !== $refused) {
            $decision['action'] = 'failed';
            $decision['errors'][] = [
                'field' => 'key',
                'code' => $refused,
                'message' => sprintf(
                    RecordWriter::PREDATES_WRITE === $refused
                        ? 'A %s matching the record "%s" existed before its write began and has no key, so it is not '
                            . 'taken over. Give it the key %s, or change the record'
                        : 'A %s matching the record "%s" was registered after its write began, not by it, and has no '
                            . 'key, so it is not taken over. Give it the key %s, or change the record',
                    $entity,
                    $key,
                    Migrator::META_KEY,
                ),
            ];
            return $decision;
        }
        if ('create' === $mode && null !== $existing && ! $own) {
            $decision['warnings'][] = [
                'field' => 'key',
                'code' => 'exists',
                'message' => sprintf('An entry with the key "%s" exists; rules.mode is create', $key),
            ];
            return $decision;
        }
        if ('update' === $mode && null === $existing) {
            $decision['warnings'][] = [
                'field' => 'key',
                'code' => 'not_found',
                'message' => sprintf('No entry has the key "%s"; rules.mode is update', $key),
            ];
            return $decision;
        }

        $newTerms = [];
        foreach ($mapped->taxonomies as $taxonomy => $paths) {
            $taxonomy = (string) $taxonomy;
            if (null === $paths) {
                continue;
            }
            $resolved = $this->terms->resolve($taxonomy, $paths, $t->taxonomies()[$taxonomy] ?? [], true);
            if (! isset($resolved['ids'])) {
                $decision['errors'][] = [
                    'field' => 'taxonomies.' . $taxonomy,
                    'code' => (string) ($resolved['code'] ?? ''),
                    'message' => (string) ($resolved['message'] ?? ''),
                ];
                continue;
            }
            $newTerms[$taxonomy] = $resolved['new'];
        }
        if ([] !== $decision['errors']) {
            $decision['action'] = 'failed';
            return $decision;
        }

        if (null === $existing) {
            $decision['action'] = 'create';
            foreach ($values as $name => $value) {
                if (null !== $value) {
                    $decision['changes'][] = [
                        'field' => $name,
                        'before' => null,
                        'after' => self::shown($name, $value, $newTerms),
                    ];
                }
            }
            if (null !== $password) {
                $decision['changes'][] = ['field' => 'user_pass', 'before' => null, 'after' => self::PASSWORD_SET];
            }
            return $decision;
        }

        $stored = get_metadata($entity, $existing, Fingerprints::META_KEY, true);
        $stored = is_array($stored) ? $stored : [];
        foreach ($values as $name => $value) {
            if (($stored[$name] ?? null) === $fingerprints[$name]) {
                continue;
            }
            [$before, $after, $how] = $this->current($t, $entity, $existing, $name, $value);
            if (! isset($newTerms[substr($name, 11)]) || [] === $newTerms[substr($name, 11)]) {
                if (Diff::same($before, $after, $how)) {
                    $decision['refresh'] = true;
                    continue;
                }
            }
            $decision['changes'][] = [
                'field' => $name,
                'before' => self::shownBefore($before),
                'after' => self::shown($name, $value, $newTerms),
            ];
        }
        if (null !== $password && self::updates($t, 'user_pass') && ! self::isPassword($existing, $password)) {
            $decision['changes'][] = ['field' => 'user_pass', 'before' => null, 'after' => self::PASSWORD_SET];
        }
        $decision['action'] = [] === $decision['changes'] ? 'unchanged' : 'update';

        return $decision;
    }

    /**
     * Whether `rules.updateFields` names the field.
     */
    private static function updates(Template $t, string $field): bool
    {
        $listed = $t->rules()['updateFields'] ?? null;

        return is_array($listed) && in_array($field, $listed, true);
    }

    /**
     * Whether `$password` is the user's password now, checked against the stored hash without writing (no rehash: no
     * user id is passed).
     */
    private static function isPassword(int $userId, string $password): bool
    {
        $user = get_userdata($userId);

        return $user instanceof WP_User && wp_check_password($password, $user->user_pass);
    }

    /**
     * Each mapping name and the value the template mapped for it: the fields by target, `slug`, `publishAt`, and
     * `taxonomies.<name>`.
     *
     * @return array<string, mixed>
     */
    public static function mappedValues(Template $t, MappedRecord $mapped): array
    {
        $values = [];
        foreach ($mapped->fields as $field => $value) {
            $values[(string) $field] = $value;
        }
        if (null !== $t->slug()) {
            $values['slug'] = $mapped->slug;
        }
        if ($mapped->hasPublishAt) {
            $values['publishAt'] = $mapped->publishAt;
        }
        foreach ($mapped->taxonomies as $taxonomy => $paths) {
            $values['taxonomies.' . $taxonomy] = $paths;
        }

        return $values;
    }

    /**
     * The values as fingerprinted: taxonomy paths as a set, in a fixed order.
     *
     * @param  array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function canonical(array $values): array
    {
        foreach ($values as $name => $value) {
            if (str_starts_with($name, 'taxonomies.') && is_array($value)) {
                $values[$name] = self::pathSet($value);
            }
        }

        return $values;
    }

    /**
     * @param  array<mixed> $paths
     * @return list<mixed>
     */
    private static function pathSet(array $paths): array
    {
        $paths = array_values($paths);
        usort($paths, static fn (mixed $a, mixed $b): int => strcmp(
            Fingerprints::stableJson($a),
            Fingerprints::stableJson($b),
        ));

        return array_values(array_unique($paths, SORT_REGULAR));
    }

    /**
     * What the entity holds now for a mapping name, what the mapping would store, and how the two compare.
     *
     * @return array{0: mixed, 1: mixed, 2: string}
     */
    private function current(Template $t, string $entity, int $id, string $name, mixed $value): array
    {
        if (str_starts_with($name, 'taxonomies.')) {
            $taxonomy = substr($name, 11);
            $bySlug = 'label' !== ($t->taxonomies()[$taxonomy]['match'] ?? 'slug');
            $after = is_array($value) ? array_map(
                static fn (mixed $path): array => array_map(
                    static fn (mixed $s): string => $bySlug ? sanitize_title((string) $s) : (string) $s,
                    (array) $path,
                ),
                $value,
            ) : [];
            return [self::pathSet(self::termPaths($id, $taxonomy, $bySlug)), self::pathSet($after), Diff::DEEP];
        }
        if ('slug' === $name) {
            return [self::core($entity, $id, FieldTarget::SLUG_FIELD[$entity] ?? 'post_name'), $value, Diff::PLAIN];
        }
        if ('publishAt' === $name) {
            return [self::postDate($id), $value, Diff::INSTANT];
        }
        $mapping = $t->fields()[$name] ?? [];
        $how = Diff::comparisonOf(is_array($mapping) ? $mapping : []);
        $prefixes = $this->prefixes ?? DestinationRegistry::getInstance()->prefixes();
        $parsed = FieldTarget::parse($name, $entity, $prefixes);
        if (! $parsed instanceof FieldTarget) {
            return [null, $value, $how];
        }
        switch ($parsed->kind) {
            case 'core':
                if ('post' === $entity && 'post_date' === $parsed->name) {
                    return [self::postDate($id), $value, Diff::INSTANT];
                }
                if (in_array($parsed->name, ['post_author', 'post_parent', 'menu_order', 'parent'], true)) {
                    $before = (int) self::core($entity, $id, $parsed->name);
                    return [$before, null === $value ? 0 : (int) $value, Diff::PLAIN];
                }
                if ('user_pass' === $parsed->name) {
                    return [null, $value, Diff::PLAIN];
                }
                $after = null === $value ? '' : RecordWriter::text($value);
                return [self::core($entity, $id, $parsed->name), $after, Diff::PLAIN];
            case 'meta':
                $before = metadata_exists($entity, $id, $parsed->name)
                    ? get_metadata($entity, $id, $parsed->name, true)
                    : null;
                $after = RecordWriter::metaValue($value);
                return [$before, $after, is_array($after) || is_array($before) ? Diff::DEEP : Diff::PLAIN];
            case 'acf':
                $object = match ($entity) {
                    'user' => 'user_' . $id,
                    'term' => 'term_' . $id,
                    default => $id,
                };
                $before = function_exists('get_field') ? get_field($parsed->name, $object, false) : null;
                return [$before, RecordWriter::plain($value), Diff::DEEP];
            default:
                return [null, $value, $how];
        }
    }

    private static function core(string $entity, int $id, string $field): mixed
    {
        $object = match ($entity) {
            'user' => get_userdata($id),
            'term' => get_term($id),
            default => get_post($id),
        };
        if ($object instanceof WP_Post || $object instanceof WP_Term || $object instanceof WP_User) {
            $value = $object->{$field} ?? null;
            return is_scalar($value) ? (string) $value : $value;
        }

        return null;
    }

    private static function postDate(int $id): ?string
    {
        $post = get_post($id);
        $gmt = $post instanceof WP_Post ? $post->post_date_gmt : '';
        if ('' === $gmt || str_starts_with($gmt, '0000')) {
            return null;
        }
        $at = strtotime($gmt . ' UTC');

        return false === $at ? null : gmdate('Y-m-d\TH:i:s.000\Z', $at);
    }

    /**
     * The entity's terms in a taxonomy, each as its path from the root: slugs, or names for `match: "label"`.
     *
     * @return list<list<string>>
     */
    private static function termPaths(int $id, string $taxonomy, bool $bySlug): array
    {
        $terms = wp_get_object_terms($id, $taxonomy);
        if (! is_array($terms)) {
            return [];
        }
        $paths = [];
        foreach ($terms as $term) {
            if (! $term instanceof WP_Term) {
                continue;
            }
            $path = [];
            $at = $term;
            $guard = 0;
            while ($at instanceof WP_Term && $guard++ < 100) {
                array_unshift($path, $bySlug ? $at->slug : html_entity_decode($at->name, ENT_QUOTES));
                $at = $at->parent > 0 ? get_term($at->parent, $taxonomy) : null;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * How a change shows a mapped value: taxonomy paths as "Parent > Child", a term not created yet marked new.
     *
     * @param array<string, list<string>> $newTerms
     */
    private static function shown(string $name, mixed $value, array $newTerms): mixed
    {
        if (str_starts_with($name, 'taxonomies.') && is_array($value)) {
            $new = $newTerms[substr($name, 11)] ?? [];
            $out = [];
            foreach ($value as $path) {
                $text = implode(' > ', array_map('strval', (array) $path));
                $out[] = in_array($text, $new, true) ? $text . ' (new term)' : $text;
            }
            return [] === $out ? null : $out;
        }

        return RecordWriter::plain($value);
    }

    private static function shownBefore(mixed $before): mixed
    {
        if (is_array($before) && array_is_list($before) && [] !== $before && is_array($before[0])) {
            return array_map(static fn (mixed $p): string => implode(' > ', array_map('strval', (array) $p)), $before);
        }

        return '' === $before || [] === $before ? null : $before;
    }
}
