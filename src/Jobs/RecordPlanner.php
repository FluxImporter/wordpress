<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Importer\UserPermissions;
use FluxImporter\Media\Attachment;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\FieldTarget;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\PublishedAt;
use FluxImporter\Template\Template;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * What a mapped record would do (spec J8, J9; EmDash's `planRecord`): find its entity by key, apply `rules.mode`,
 * then `create`, `update` with the changed fields, or `unchanged`. A mapping name whose fingerprint equals the one
 * the entity keeps, on an entity that still holds what the import last wrote for it (the written state), is
 * unchanged; any other compares the entity's value with what the mapping would write (`Diff::same`), so a re-import
 * writes the feed's value over an editor's change unless `rules.protectEdited` keeps it. Nothing is written, and no
 * term is created.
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
 *     adopted: bool,
 *     names: list<string>,
 *     refreshed: list<string>,
 *     held: list<string>,
 *     unconfirmed: list<string>,
 *     republish: bool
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
     * A mapped `user_pass` is write-only (Ruling 28): it is not fingerprinted and shows as `PASSWORD_SET`. Only a new
     * user gets it (WordPress.org review, round 1): an import never changes an existing user's password.
     *
     * A user record the user running the import may not write (`UserPermissions`) fails with `user_not_allowed`.
     *
     * Parity slice 8 (spec M1, M2, M4, M18): `rules.mode` skips as EmDash's `modeSkip`; an update plans only the
     * mappings `rules.updateFields` lists (`names`), keeping the others' fingerprints; `rules.protectEdited` drops the
     * change of each mapping edited since the import last wrote it (the written state, `Owner::META_WRITTEN`); a key
     * whose post the missing phase moved to the Trash is a `conflict`; and one the phase unpublished is published
     * again when `$publish`.
     *
     * `$parents` is a dry run's planned parents by entity (`parentLoop()`).
     *
     * @param  array<int, int> $parents
     * @return Decision
     */
    public function decide(
        Template $t,
        MappedRecord $mapped,
        ?RecordRow $prior = null,
        bool $publish = true,
        array $parents = []
    ): array {
        $entity = $t->entity() ?? 'post';
        $key = (string) $mapped->key;
        $existing = $this->writer->find($t, $key, true);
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
        // A scheduled post the write leaves scheduled keeps its date, which is its schedule (§11.3).
        $scheduled = 'post' === $entity && null !== $existing && array_key_exists('publishedAt', $values)
            && self::leavesScheduled($t, $mapped, $existing, $values, $publish);
        if ($scheduled) {
            unset($values['publishedAt']);
        }
        $password = null;
        if ('user' === $entity && array_key_exists('user_pass', $values)) {
            // Any type the template gives it is a password all the same (Ruling 29): read as text.
            $raw = $values['user_pass'];
            $password = is_scalar($raw) && '' !== RecordWriter::text($raw) ? RecordWriter::text($raw) : null;
            unset($values['user_pass']);
        }
        $fingerprints = Fingerprints::of(self::canonical($t, $values));
        $decision = [
            'action' => 'unchanged',
            'entityId' => $existing,
            'changes' => [],
            'warnings' => [],
            'errors' => [],
            'fingerprints' => $fingerprints,
            'refresh' => false,
            'adopted' => $adopted,
            'names' => array_map('strval', array_keys($values)),
            'refreshed' => [],
            'held' => [],
            'unconfirmed' => [],
            'republish' => false,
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
        if (null === $existing && 'post' === $entity) {
            // A key whose post the missing phase moved to the Trash (EmDash's `trashedByImport`).
            $trashed = $this->writer->trashed($t, $key);
            $mark = null === $trashed ? null : Owner::mark($trashed);
            if (null !== $trashed && 'trash' === ($mark['action'] ?? null)) {
                $decision['action'] = 'conflict';
                $decision['entityId'] = $trashed;
                $decision['errors'][] = [
                    'code' => 'missing_trashed',
                    'message' => self::trashedMessage($mark['jobId']),
                ];
                return $decision;
            }
        }
        $skip = Rules::modeSkip($mode, $existing, $own ? RecordRow::WRITING : null, null);
        if (null !== $skip) {
            $decision['warnings'][] = $skip;
            return $decision;
        }
        $denied = 'user' === $entity ? UserPermissions::problem($existing, $values) : null;
        if (null !== $denied) {
            // WordPress.org review, round 1: the user running the import must be allowed this user's write.
            $decision['action'] = 'failed';
            $decision['errors'][] = $denied;
            return $decision;
        }
        $listed = $t->rules()['updateFields'] ?? null;
        $listed = is_array($listed) ? array_values(array_map('strval', $listed)) : null;
        if ($scheduled && [] !== Rules::narrow(['publishedAt'], $listed)) {
            $decision['warnings'][] = self::scheduledWarning();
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
                        'after' => self::isMedia($t, $name)
                            ? self::mediaShown($mapped->media[$name] ?? null)
                            : self::shown($name, $value, $newTerms),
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
        if ($scheduled && is_string($stored['publishedAt'] ?? null)) {
            // Not written, so the fingerprint it has stays.
            $decision['fingerprints']['publishedAt'] = $stored['publishedAt'];
        }
        $names = Rules::narrow($decision['names'], $listed);
        $decision['names'] = $names;
        $loop = self::parentLoop($t, $entity, $existing, $values, $names, $parents);
        if (null !== $loop) {
            // WordPress would store 0 in its place and say nothing (parity slice 11 fix round 1, I2).
            $decision['action'] = 'failed';
            $decision['errors'][] = $loop;
            return $decision;
        }
        // An unlisted mapping keeps the fingerprint it has (EmDash's `narrowRecord`).
        foreach (array_diff(array_keys($values), $names) as $name) {
            if (is_string($stored[$name] ?? null)) {
                $decision['fingerprints'][$name] = $stored[$name];
            } else {
                unset($decision['fingerprints'][$name]);
            }
        }
        $protect = true === ($t->rules()['protectEdited'] ?? false);
        $written = Owner::written($entity, $existing);
        $unmoved = null !== $written && self::unmoved($entity, $existing, $written);
        $ahead = 'post' === $entity && RecordWriter::scheduledAhead($existing);
        // The update leaves the post's date, its schedule, alone: so WordPress keeps it `future` (§11.3).
        $keepsDate = $ahead && ! array_key_exists('publishAt', $values) && ! in_array('post_date', $names, true)
            && (! in_array('publishedAt', $names, true)
                || ($stored['publishedAt'] ?? null) === $fingerprints['publishedAt']);
        $current = [];
        foreach ($names as $name) {
            $value = $values[$name];
            $media = self::isMedia($t, $name);
            if ($ahead && 'publishedAt' === $name && ($stored[$name] ?? null) === $fingerprints[$name]) {
                // A post scheduled ahead, by an editor too, keeps its date while the feed's is the same: on WordPress
                // the date is the schedule (§11.3), which EmDash's scheduling leaves apart from the published date.
                continue;
            }
            // Skipped only while the feed sends what it sent last and the entity still holds what that write left:
            // what kses or slug uniquing made of it stays unchanged, and an editor's change is compared like any
            // other (template-format.md §1, `rules` as on EmDash). A media mapping with `refresh` is always compared:
            // its file may have changed (spec I7).
            if (
                ($stored[$name] ?? null) === $fingerprints[$name]
                && ! ($media && self::refreshes($t, $name))
                && $this->holdsWritten($t, $entity, $existing, $name, $written)
            ) {
                // The import's a moment ago, so what this record's write does to it is the write's: the stamp keeps it.
                // A save by someone else between this plan and that stamp would be kept as the import's too: WordPress
                // has no revision to refuse the write on, as EmDash's `rev_conflict` does.
                $decision['held'][] = $name;
                continue;
            }
            if ($media) {
                // The attachment the entity holds against the one the URL became (parity slice 9, spec I13).
                $before = $this->current($t, $entity, $existing, $name, null)[0];
                $current[$name] = Fingerprints::fingerprint($before);
                $after = null === $value ? null : ($mapped->media[$name] ?? null);
                if (! is_string($after) && $before === $after) {
                    $decision['refresh'] = true;
                    $decision['refreshed'][] = $name;
                    continue;
                }
                $decision['changes'][] = ['field' => $name, 'before' => $before, 'after' => self::mediaShown($after)];
                continue;
            }
            [$before, $after, $how] = 'publishAt' === $name && null !== $mapped->publishedAt
                // D15 (review I1): the record is dated by publishedAt, so a publishAt that doesn't schedule it only
                // publishes it: compared by status, never by date.
                ? [get_post_status($existing), 'publish', Diff::PLAIN]
                : $this->current($t, $entity, $existing, $name, $value);
            if ('post_status' === $name && $keepsDate && 'publish' === $after) {
                // What WordPress stores for a `publish` post whose date stays ahead: it stays scheduled.
                $after = 'future';
            }
            $current[$name] = Fingerprints::fingerprint($before);
            if (! isset($newTerms[substr($name, 11)]) || [] === $newTerms[substr($name, 11)]) {
                if (Diff::same($before, $after, $how)) {
                    $decision['refresh'] = true;
                    $decision['refreshed'][] = $name;
                    continue;
                }
            }
            $decision['changes'][] = [
                'field' => $name,
                'before' => self::shownBefore($before),
                'after' => self::shown($name, $value, $newTerms),
            ];
        }
        $decision['action'] = [] === $decision['changes'] ? 'unchanged' : 'update';
        if ($protect) {
            // Only a mapping the plan changes can be guarded (EmDash's `protectedMappings`).
            $changed = array_values(array_intersect($names, array_column($decision['changes'], 'field')));
            $guarded = Rules::edited($changed, $written, $current);
            // A value WordPress can't read back is never protected: it is written when the feed's value changes
            // (template-format.md §1), or a name marked unconfirmed would never hold its state and warn forever.
            // Nor is a mapped `post_status` the missing phase unpublished while its key was gone: the import's own
            // draft, which the record publishes again as it does an unmapped one (`republish`).
            $unpublished = 'post' === $entity && 'unpublish' === (Owner::mark($existing)['action'] ?? null)
                && 'draft' === get_post_status($existing);
            $guarded = array_values(array_filter(
                $guarded,
                fn (string $name): bool => $this->readable($t, $entity, $name)
                    && ! ($unpublished && 'post_status' === $name),
            ));
            if ($unmoved) {
                // A name with no written state on a post nobody saved since the import's last write (EmDash's
                // `unmoved`): the import left it out then (a blank slug, an empty date) or the template gained it. A
                // name the written state marks unconfirmed has a state, `Owner::UNCONFIRMED`, so it stays guarded.
                $guarded = array_values(array_filter(
                    $guarded,
                    static fn (string $name): bool => array_key_exists($name, $written),
                ));
            }
            $kept = Rules::protect(
                ['action' => $decision['action'], 'changes' => $decision['changes']],
                $names,
                $guarded,
            );
            $decision['action'] = $kept['plan']['action'];
            $decision['changes'] = $kept['plan']['changes'];
            $decision['warnings'] = array_merge($decision['warnings'], $kept['warnings']);
            foreach ($kept['protected'] as $name) {
                // Not written, so not fingerprinted: the next run compares it again.
                if (is_string($stored[$name] ?? null)) {
                    $decision['fingerprints'][$name] = $stored[$name];
                } else {
                    unset($decision['fingerprints'][$name]);
                }
                if (! array_key_exists($name, $written ?? [])) {
                    $decision['unconfirmed'][] = $name;
                }
            }
        }
        if ('post' === $entity && ! $unmoved) {
            // Saved since the import's last write (EmDash's `unconfirmedOf`): a name the import hasn't written may be
            // someone's, so the stamp marks the ones this write doesn't keep, and a later unmoved post doesn't vouch
            // for them.
            foreach (self::templateNames($t) as $name) {
                if (! array_key_exists($name, $written ?? []) && $this->readable($t, $entity, $name)) {
                    $decision['unconfirmed'][] = $name;
                }
            }
        }
        $decision['unconfirmed'] = array_values(array_unique($decision['unconfirmed']));
        if ($publish && 'post' === $entity && ! array_key_exists('post_status', $values)) {
            $mark = Owner::mark($existing);
            if ('unpublish' === ($mark['action'] ?? null) && 'draft' === get_post_status($existing)) {
                // The missing phase unpublished it, and its key is back (EmDash's own pending state).
                $decision['republish'] = true;
                $decision['changes'][] = ['field' => 'post_status', 'before' => 'draft', 'after' => 'publish'];
                $decision['action'] = 'update';
            }
        }
        if (RecordWriter::offSite($entity, $existing)) {
            // A user this site's rollback took off it (Rulings 50, 51): the update adds them back, changed or not.
            $decision['action'] = 'update';
            $decision['warnings'][] = [
                'code' => 'added_to_site',
                'message' => 'The user\'s network account was added back to this site',
            ];
        }

        return $decision;
    }

    /**
     * EmDash's `MISSING_TRASHED_MESSAGE`.
     */
    public static function trashedMessage(int $jobId): string
    {
        return sprintf(
            'Not imported: the import moved this entry to Trash because it was missing from an earlier feed (job %d); '
            . 'restore it from Trash, or roll that job back, then retry',
            $jobId,
        );
    }

    /**
     * The written state after a write (spec M3): the fingerprint of what the entity holds now for each of `$names`
     * over `$base` (the state it kept), and a post's status and modified time.
     *
     * `$unconfirmed` names (the plan's) that the state still lacks get `Owner::UNCONFIRMED`.
     *
     * @param  list<string>               $names
     * @param  array<string, string>|null $base
     * @param  list<string>               $unconfirmed
     * @return array<string, string>
     */
    public function writtenState(Template $t, int $id, array $names, ?array $base, array $unconfirmed = []): array
    {
        $entity = $t->entity() ?? 'post';
        $state = $base ?? [];
        unset($state[Owner::STATUS], $state[Owner::MODIFIED]);
        foreach ($this->held($t, $id, $names) as $name => $fp) {
            $state[$name] = $fp;
        }
        foreach ($unconfirmed as $name) {
            if (! array_key_exists($name, $state)) {
                $state[$name] = Owner::UNCONFIRMED;
            }
        }
        if ('post' === $entity) {
            clean_post_cache($id);
            $state += Owner::postState($id);
        }

        return $state;
    }

    /**
     * The fingerprint of what the entity holds for each mapping name (EmDash's `fingerprintsOf(currentForms)`).
     *
     * @param  list<string> $names
     * @return array<string, string>
     */
    public function held(Template $t, int $id, array $names): array
    {
        $entity = $t->entity() ?? 'post';
        $out = [];
        foreach ($names as $name) {
            if ('user_pass' === $name || str_starts_with($name, '@')) {
                continue;
            }
            $out[$name] = Fingerprints::fingerprint($this->current($t, $entity, $id, $name, null)[0]);
        }

        return $out;
    }

    /**
     * Whether the post was saved by nobody since the import's last write (EmDash's `writtenRev`, which WordPress
     * doesn't have): its `post_modified_gmt` is still the written state's `@modified`. Users and terms keep no such
     * time, so they never read as unmoved.
     *
     * @param array<string, string> $written
     */
    private static function unmoved(string $entity, int $id, array $written): bool
    {
        $post = 'post' === $entity ? get_post($id) : null;

        return $post instanceof WP_Post && isset($written[Owner::MODIFIED])
            && $written[Owner::MODIFIED] === $post->post_modified_gmt;
    }

    /**
     * Whether the entity still holds, for the mapping name, what the import's last write left: its written-state
     * fingerprint (`Owner::META_WRITTEN`) equals the fingerprint of what it holds now, read as `held()` reads it. False
     * without a written state for the name, so such a name (a legacy entity's included) is compared on every run until
     * a write or a refresh keeps one. It costs one read per mapping of an unchanged record: the post and meta caches
     * hold most, and each taxonomy mapping reads its terms.
     *
     * @param array<string, string>|null $written
     */
    private function holdsWritten(Template $t, string $entity, int $id, string $name, ?array $written): bool
    {
        $was = $written[$name] ?? null;

        return null !== $was && $was === Fingerprints::fingerprint($this->current($t, $entity, $id, $name, null)[0]);
    }

    /** How far up a parent's ancestors a loop is looked for (EmDash's `pathOf` walks at most as far). */
    public const MAX_ANCESTORS = 100;

    /**
     * The `parent_loop` error when the update would make the entity its own parent or ancestor (parity slice 11 fix
     * round 1, I2): a post's `post_parent` or a term's `parent` that is the entity, or whose ancestors include it.
     * WordPress's `wp_check_post_hierarchy_for_loops` and `wp_check_term_hierarchy_for_loops` would store 0 instead,
     * so the record would say one parent and the site hold another. Only a mapping the update writes is checked.
     *
     * `$parents` lays a dry run's planned parents over the site's (Ruling 60, I-N1), so the dry run reads the hierarchy
     * as the real run, which writes record by record, will find it at this record.
     *
     * @param  array<string, mixed> $values
     * @param  list<string>         $names
     * @param  array<int, int>      $parents
     * @return array{field: string, code: string, message: string}|null
     */
    private static function parentLoop(
        Template $t,
        string $entity,
        int $existing,
        array $values,
        array $names,
        array $parents = []
    ): ?array {
        $field = match ($entity) {
            'post' => 'post_parent',
            'term' => 'parent',
            default => null,
        };
        if (null === $field || ! in_array($field, $names, true) || ! is_int($values[$field] ?? null)) {
            return null;
        }
        $parent = $values[$field];
        $taxonomy = RecordWriter::hint($t);
        $kind = 'post' === $entity ? 'post' : $taxonomy . ' term';
        $at = $parent;
        for ($i = 0; $at > 0 && $i <= self::MAX_ANCESTORS; ++$i) {
            if ($at === $existing) {
                return [
                    'field' => $field,
                    'code' => 'parent_loop',
                    'message' => $parent === $existing
                        ? sprintf('The %s %d can\'t be its own parent', $kind, $existing)
                        : sprintf(
                            'The parent %d is below the %s %d, so it would make a loop',
                            $parent,
                            $kind,
                            $existing,
                        ),
                ];
            }
            if (array_key_exists($at, $parents)) {
                // A parent an earlier record of this dry run plans to write (Ruling 60, I-N1).
                $at = $parents[$at];
            } elseif ('post' === $entity) {
                $at = (int) wp_get_post_parent_id($at);
            } else {
                $term = get_term($at, $taxonomy);
                $at = $term instanceof WP_Term ? $term->parent : 0;
            }
        }

        return null;
    }

    /**
     * Each mapping name and the value the template mapped for it: the fields by target, `slug` when it writes one,
     * `publishAt`, `publishedAt` when it has a date, and `taxonomies.<name>`.
     *
     * @return array<string, mixed>
     */
    public static function mappedValues(Template $t, MappedRecord $mapped): array
    {
        $values = [];
        foreach ($mapped->fields as $field => $value) {
            $values[(string) $field] = $value;
        }
        if (null !== $t->slug() && null !== $mapped->slug) {
            // A blank slug writes none, so it is no mapping to compare (template-format.md §1).
            $values['slug'] = $mapped->slug;
        }
        if ($mapped->hasPublishAt) {
            $values['publishAt'] = $mapped->publishAt;
        }
        if (is_string($mapped->publishedAt)) {
            // An empty date writes nothing, so it is no mapping to compare (template-format.md §11.1).
            $values['publishedAt'] = $mapped->publishedAt;
        }
        foreach ($mapped->taxonomies as $taxonomy => $paths) {
            $values['taxonomies.' . $taxonomy] = $paths;
        }

        return $values;
    }

    /**
     * The values as fingerprinted: taxonomy paths as a set, in a fixed order; a media value as `{url, alt}`, as before
     * attachment objects, or for an attachment object as `{key, alt}`, since its URL changes on every fetch
     * (template-format.md §12.2).
     *
     * @param  array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function canonical(Template $t, array $values): array
    {
        foreach ($values as $name => $value) {
            if (str_starts_with($name, 'taxonomies.') && is_array($value)) {
                $values[$name] = self::pathSet($value);
            } elseif (is_array($value) && self::isMedia($t, $name)) {
                $values[$name] = self::mediaIdentity($value);
            }
        }

        return $values;
    }

    /**
     * What a media value is fingerprinted by: the URL for one given as text (its key follows from it), the key for an
     * attachment object; and its alt.
     *
     * @param  array<mixed> $value
     * @return array<string, mixed>
     */
    private static function mediaIdentity(array $value): array
    {
        $key = $value['key'] ?? null;
        if (is_string($key) && str_starts_with($key, Attachment::KEY_PREFIX)) {
            return ['key' => $key, 'alt' => $value['alt'] ?? null];
        }

        return ['url' => $value['url'] ?? null, 'alt' => $value['alt'] ?? null];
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
        if ('publishAt' === $name || 'publishedAt' === $name) {
            // Both sides are whole seconds: `post_date_gmt`, and the truncated published date (D16).
            return [self::postDate($id), $value, Diff::INSTANT];
        }
        $mapping = $t->fields()[$name] ?? [];
        $how = Diff::comparisonOf(is_array($mapping) ? $mapping : []);
        $prefixes = $this->prefixes ?? DestinationRegistry::getInstance()->prefixes();
        $parsed = FieldTarget::parse($name, $entity, $prefixes);
        if (! $parsed instanceof FieldTarget) {
            return [null, $value, $how];
        }
        if (self::isMedia($t, $name)) {
            return [self::attachmentHeld($entity, $id, $parsed), $value, Diff::PLAIN];
        }
        switch ($parsed->kind) {
            case 'core':
                if ('post' === $entity && 'post_date' === $parsed->name) {
                    return [self::postDate($id), $value, Diff::INSTANT];
                }
                if (in_array($parsed->name, ['post_author', 'post_parent', 'menu_order', 'parent'], true)) {
                    $before = (int) self::core($entity, $id, $parsed->name);
                    // A dry run's parent it would create first (parity slice 11, spec D6) is text: never the same.
                    $after = is_string($value) && ! is_numeric($value) ? $value : (int) $value;
                    return [$before, $after, Diff::PLAIN];
                }
                if ('user_pass' === $parsed->name) {
                    return [null, $value, Diff::PLAIN];
                }
                $after = null === $value ? '' : RecordWriter::text($value);
                $future = 'post' === $entity && 'post_status' === $parsed->name && 'future' === $after;
                if ($future && ! RecordWriter::dateAhead($id)) {
                    // What WordPress stores for a `future` post whose date has passed (its cron publishes one too).
                    $after = 'publish';
                }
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

    /**
     * Whether `current()` reads back what the entity holds for the mapping name. Not for a destination plugin's
     * prefixed field, a user's role, a password, an ACF field without ACF, or a key that no longer parses: each reads
     * as null, so it can't tell an editor's change from the import's write and is never protected or marked
     * unconfirmed (template-format.md §1).
     */
    private function readable(Template $t, string $entity, string $name): bool
    {
        if (str_starts_with($name, 'taxonomies.') || in_array($name, ['slug', 'publishAt', 'publishedAt'], true)) {
            return true;
        }
        $parsed = FieldTarget::parse($name, $entity, $this->prefixes ?? DestinationRegistry::getInstance()->prefixes());
        if (! $parsed instanceof FieldTarget) {
            return false;
        }

        return match ($parsed->kind) {
            'core' => self::isMedia($t, $name)
                ? 'post_thumbnail' === $parsed->name
                : ! in_array($parsed->name, ['role', 'user_pass'], true),
            'meta' => true,
            'acf' => function_exists('get_field'),
            default => false,
        };
    }

    /**
     * Whether the mapping is an `image` or `file` mapping.
     */
    public static function isMedia(Template $t, string $name): bool
    {
        $type = $t->fields()[$name]['type'] ?? null;

        return 'image' === $type || 'file' === $type;
    }

    private static function refreshes(Template $t, string $name): bool
    {
        return true === ($t->fields()[$name]['refresh'] ?? false);
    }

    /**
     * How a change shows a media mapping's attachment: its id, or the URL a download would store (EmDash's
     * `newMedia`).
     */
    private static function mediaShown(int|string|null $after): int|string|null
    {
        return is_string($after) ? 'new media from ' . $after : $after;
    }

    /**
     * The attachment id the entity holds where a media mapping writes (spec I13): the featured image, a meta value,
     * ACF's raw value; null for none, or for a prefixed field, which can't be read back.
     */
    private static function attachmentHeld(string $entity, int $id, FieldTarget $target): ?int
    {
        $raw = null;
        if ('core' === $target->kind && 'post_thumbnail' === $target->name) {
            $raw = get_post_meta($id, '_thumbnail_id', true);
        } elseif ('meta' === $target->kind) {
            $raw = get_metadata($entity, $id, $target->name, true);
        } elseif ('acf' === $target->kind && function_exists('get_field')) {
            $object = match ($entity) {
                'user' => 'user_' . $id,
                'term' => 'term_' . $id,
                default => $id,
            };
            $raw = get_field($target->name, $object, false);
        }
        $held = is_numeric($raw) ? (int) $raw : 0;

        return $held > 0 ? $held : null;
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

    /**
     * @return array{field: string, code: string, message: string}
     */
    private static function scheduledWarning(): array
    {
        return [
            'field' => 'publishedAt',
            'code' => PublishedAt::SCHEDULED_CODE,
            'message' => PublishedAt::SCHEDULED_MESSAGE,
        ];
    }

    /**
     * Whether the update leaves a `future` post scheduled (template-format.md §11.3), so its date, which is its
     * schedule, is not written: `publishAt` doesn't publish or reschedule it, and the status it ends with is still
     * `future`. The post keeps its status (`publish: false`, or a mapped status the update doesn't send), or a mapped
     * status is `future`; and its date is still a minute or more ahead, as WordPress requires of a `future` post. Any
     * other write publishes it, or makes it a draft, and writes the date. `RecordWriter::writePost()` makes the same
     * test on what the write sends (with `RecordWriter::scheduledAhead()`).
     *
     * @param array<string, mixed> $values
     */
    private static function leavesScheduled(
        Template $t,
        MappedRecord $mapped,
        int $existing,
        array $values,
        bool $publish
    ): bool {
        if ($mapped->hasPublishAt || ! RecordWriter::scheduledAhead($existing)) {
            return false;
        }
        $status = $values['post_status'] ?? null;
        $status = null === $status ? '' : RecordWriter::text($status);
        if ('' === $status) {
            return ! $publish;
        }

        return 'future' === $status || ! self::listed($t, 'post_status');
    }

    /**
     * Whether an update writes the mapping: `rules.updateFields` lists it, or lists nothing.
     */
    private static function listed(Template $t, string $name): bool
    {
        $listed = $t->rules()['updateFields'] ?? null;

        return ! is_array($listed) || in_array($name, $listed, true);
    }

    /**
     * Every mapping name the template has: its fields' targets, `slug`, `publishAt`, `publishedAt` and
     * `taxonomies.<name>`, whether or not a record gives each a value.
     *
     * @return list<string>
     */
    private static function templateNames(Template $t): array
    {
        $names = array_map('strval', array_keys($t->fields()));
        $optional = ['slug' => $t->slug(), 'publishAt' => $t->publishAt(), 'publishedAt' => $t->publishedAt()];
        foreach ($optional as $name => $map) {
            if (null !== $map) {
                $names[] = $name;
            }
        }
        foreach (array_keys($t->taxonomies()) as $taxonomy) {
            $names[] = 'taxonomies.' . $taxonomy;
        }

        return array_values(array_diff($names, ['user_pass']));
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
