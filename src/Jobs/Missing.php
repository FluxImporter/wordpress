<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\Template;
use Throwable;
use WP_Error;
use WP_Post;
use wpdb;

/**
 * The missing phase (EmDash's `engine/missing.ts`; parity slice 8, spec M8-M16): after a completed first pass of an
 * import whose template has `rules.missing`, the owner's posts of the template's type that no first-pass record had
 * are counted against `maxPercent` (the count stage), then moved to the Trash or unpublished (the act stage), each one
 * journalled first, marked after, and announced through `flux_importer/record_removed`.
 *
 * The phase's state is the job's `stats.missing`: `{stage, fromSeq, cursor, owned, found, rows, removed, verdict,
 * warning?, cascade?}`.
 *
 * Parity slice 15 (template-format.md §13.4 "With its parent"): a parent the act stage removes takes the children its
 * maps linked to it along, each with the milder of the parent's action and its map's `missing`. The parent is decided
 * first, and its children only once it was removed (or a dry run plans it), so a parent a plugin keeps keeps its
 * children (review I1). A job of a template with children decides each parent in a block of `block()` row seqs: the
 * parent at the block's end, its children from the block's start, so a rollback, newest first, restores the parent
 * before them. Where a stopped step was among them is `cascade`: `{block, id, key, next}`.
 *
 * @phpstan-type State array{
 *     stage: string,
 *     fromSeq: int,
 *     cursor: int,
 *     owned: int,
 *     found: int,
 *     rows: int,
 *     removed: int,
 *     verdict: ?string,
 *     warning?: string,
 *     cascade?: array{block: int, id: int, key: string, next: int}
 * }
 * @phpstan-type Candidate array{id: int, key: string, source: ?string, status: string}
 * @phpstan-type Page array{items: list<Candidate>, more: bool, last: int}
 * @phpstan-type Child array{map: string, parentKey: string, parentId: int, action: string, cap?: bool}
 */
final class Missing
{
    public const NO_KEY_WARNING = 'Missing entries were not checked: the import read no record with a key';

    public const TRASH_OFF_WARNING = 'Missing entries were left alone: the site\'s Trash is turned off'
        . ' (EMPTY_TRASH_DAYS is 0), so moving them to the Trash would delete them for good';

    /** The messages of the phase's `unchanged` rows (EmDash's `MISSING_MESSAGES`), by code. */
    public const MESSAGES = [
        'missing_gone' => 'Nothing to do: the entry no longer exists or is in Trash',
        'missing_edited' =>
            'Left alone: the entry changed after the import last wrote it (an editor or another process)',
        'missing_pending' => 'Left alone: the entry has a draft or a schedule that is not live',
        'missing_not_live' => 'Nothing to do: the entry is not published',
        'missing_over_count' =>
            'Left alone: more entries were missing than when the import counted them; run the import again',
    ];

    public const LOCKED_MESSAGE = 'Not changed: the entry is being edited (locked)';

    public const DELETED_MESSAGE = 'Deleted: WordPress deleted the post instead of moving it to the Trash';

    /** A `writing` row whose call can't be proven (EmDash's `UNVERIFIED_MESSAGE`). */
    public const UNVERIFIED_MESSAGE =
        'Maybe changed: the import stopped while changing this entry and cannot tell whether someone changed it since';

    /** Ruling 38: a schedule saved before it could choose what its runs do with missing entries. */
    public const UNCHOSEN_WARNING = 'Missing entries were not checked: the schedule was saved before it could say '
        . 'what to do with entries missing from the feed; edit the schedule and choose a setting';

    /** Decisions between two flushes of WordPress's runtime cache in the act stage. */
    private const FLUSH_EVERY = 10;

    /** Candidates a page. */
    public const PAGE = 100;

    public function __construct(
        private readonly wpdb $wpdb,
        private readonly RecordRepository $records,
        private readonly Journal $journal,
        private readonly RecordPlanner $planner
    ) {
    }

    /**
     * Whether a completed first pass enters the phase (EmDash's `enterMissing`), and the warning of a skipped one.
     *
     * @param  array{maxPercent: int}|false|null $limit
     * @param  array<string, int>                $counters
     * @return array{enter: bool, warning: ?string}
     */
    public static function entry(array|false|null $limit, int $unkeyed, array $counters): array
    {
        if (null === $limit || false === $limit) {
            return ['enter' => false, 'warning' => null];
        }
        if ($unkeyed > 0) {
            return ['enter' => false, 'warning' => self::unkeyedWarning($unkeyed)];
        }
        $keyed = 0;
        foreach (['created', 'updated', 'unchanged', 'locked', 'conflict', 'failed'] as $counter) {
            $keyed += (int) ($counters[$counter] ?? 0);
        }
        if ($keyed <= $unkeyed) {
            return ['enter' => false, 'warning' => self::NO_KEY_WARNING];
        }

        return ['enter' => true, 'warning' => null];
    }

    /**
     * EmDash's warning, word for word, with the singular for 1 record (`rules-cases.json` `enterMissing`).
     */
    public static function unkeyedWarning(int $unkeyed): string
    {
        if (1 === $unkeyed) {
            return 'Missing entries were not checked: 1 record had no readable key (or was skipped by the reader), so '
                . 'its entry may be in the feed';
        }

        return sprintf(
            'Missing entries were not checked: %d records had no readable key (or were skipped by the reader), so '
            . 'their entries may be in the feed',
            $unkeyed,
        );
    }

    public static function foreignWarning(string $owner, string $source): string
    {
        return sprintf(
            'Missing entries were left alone: owner %s also has entries created from another saved source (%s); give '
            . 'each feed its own owner',
            $owner,
            $source,
        );
    }

    /**
     * The threshold (EmDash's `finishCount`): refused when `found × 100 > maxPercent × base`, `base` the candidates
     * less the job's creates (a real run) or all of them (a dry run). A refused dry run still plans the rows.
     *
     * @return array{verdict: string, stage: string, warning: ?string}
     */
    public static function threshold(
        int $found,
        int $owned,
        int $created,
        bool $dryRun,
        int $maxPercent,
        string $owner
    ): array {
        if (0 === $found) {
            return ['verdict' => 'act', 'stage' => 'done', 'warning' => null];
        }
        $base = $dryRun ? $owned : $owned - $created;
        if ($found * 100 <= $maxPercent * $base) {
            return ['verdict' => 'act', 'stage' => 'act', 'warning' => null];
        }
        $p = $base > 0 ? intdiv($found * 100 + $base - 1, $base) : 100;
        $what = sprintf(
            '%d of the %d entries owner %s created before this import are not in the feed (%d%%), more than the limit '
            . 'of %d%%',
            $found,
            $base,
            $owner,
            $p,
            $maxPercent,
        );
        // EmDash's sentence ends "(with force: true for an unchanged URL source)". A WordPress job reads the source's
        // last fetch and never fetches, so there is no force to add (Task 24d; `template-format.md` §3).
        $how = sprintf(
            'Check the feed, then import it again with the job option missing: { maxPercent: %d } to apply it.',
            $p,
        );

        return [
            'verdict' => 'refused',
            'stage' => $dryRun ? 'act' : 'done',
            'warning' => $dryRun
                ? sprintf('Missing entries: %s, so a real run would leave them alone. %s', $what, $how)
                : sprintf('Missing entries were left alone: %s. %s', $what, $how),
        ];
    }

    /**
     * Why the phase is skipped before it starts, or null: a schedule saved without a setting (Ruling 38,
     * `stats.missingSkip`), or a feed this job read that may not be whole (spec M9, `stats.partialFeed`, which nothing
     * sets yet: `onlyKey` answers here when it arrives). Part of a paged feed never gets here: job creation refuses
     * it (`partial_feed`, WordPress Task 28).
     *
     * @param array<string, mixed> $job
     */
    public static function wholeFeed(array $job): ?string
    {
        foreach (['missingSkip', 'partialFeed'] as $why) {
            $warning = $job['stats'][$why] ?? null;
            if (is_string($warning) && '' !== $warning) {
                return $warning;
            }
        }

        return null;
    }

    /**
     * The refused state when a page's candidates came from another saved source than the job's (EmDash's mixed-source
     * refusal), or null.
     *
     * @param  State         $m
     * @param  list<?string> $sources The page's candidates' saved sources.
     * @return State|null
     */
    public static function foreignRefusal(array $m, string $owner, array $sources, ?string $jobSource): ?array
    {
        foreach ($sources as $source) {
            if (null !== $source && $source !== $jobSource) {
                return [
                    'stage' => 'done',
                    'cursor' => 0,
                    'owned' => 0,
                    'found' => 0,
                    'verdict' => 'refused',
                    'warning' => self::foreignWarning($owner, $source),
                ] + $m;
            }
        }

        return null;
    }

    /**
     * Whether a stopped job has a missing phase's work to settle (EmDash's `settles`): a real import in its act stage.
     *
     * @param array<string, mixed> $job
     */
    public static function settles(array $job): bool
    {
        return 'import' === ($job['kind'] ?? 'import') && ! $job['dryRun']
            && 'act' === ($job['stats']['missing']['stage'] ?? null);
    }

    /**
     * The phase's state as it starts.
     *
     * @return State
     */
    public static function start(int $fromSeq): array
    {
        return [
            'stage' => 'count',
            'fromSeq' => $fromSeq,
            'cursor' => 0,
            'owned' => 0,
            'found' => 0,
            'rows' => 0,
            'removed' => 0,
            'verdict' => null,
        ];
    }

    /**
     * The state of a phase skipped with `$warning`.
     *
     * @return State
     */
    public static function skipped(int $fromSeq, string $warning): array
    {
        return ['stage' => 'done', 'verdict' => 'skipped', 'warning' => $warning] + self::start($fromSeq);
    }

    /**
     * Steps the phase until it is done, the budget is spent, or `$save` fails (the job was paused, cancelled or
     * taken over). `$save` keeps the state and the counters on the job after each page counted and each post decided.
     *
     * @param  array<string, mixed>                                    $job
     * @param  State                                                   $m
     * @param  array<string, int>                                      $counters
     * @param  Closure(array<string, mixed>, array<string, int>): bool $save
     * @return array{m: State, counters: array<string, int>, done: bool, stopped: bool}
     */
    public function run(
        array $job,
        Template $t,
        array $m,
        array $counters,
        ImportBudget $budget,
        Closure $save
    ): array {
        $repaired = false;
        while ('done' !== $m['stage']) {
            if ('count' === $m['stage']) {
                $m = $this->countPage($job, $t, $m, $counters);
                if (! $save($m, $counters)) {
                    return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                }
            } else {
                if (! $repaired) {
                    // What a stopped step saved past `rows` (fix round 1, I2): counted, settled, never overwritten.
                    [$m, $counters] = $this->repair($job, $t, $m, $counters, true);
                    $repaired = true;
                    if (! $save($m, $counters)) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                    }
                }
                // Parity slice 15: the children of a parent a stopped step removed go first (review I1).
                $cascaded = $this->cascade($job, $t, $m, $counters, $budget, $save);
                [$m, $counters] = [$cascaded['m'], $cascaded['counters']];
                if (! $cascaded['done']) {
                    return $cascaded;
                }
                $page = $this->candidates($job, $t, $m['cursor']);
                $seen = $this->records->seen((int) $job['id'], $m['fromSeq'], $page['items']);
                $decided = 0;
                $block = self::block($job);
                foreach ($page['items'] as $candidate) {
                    $m['cursor'] = $candidate['id'];
                    $id = $candidate['id'];
                    if (in_array($id, $seen['imported'], true) || in_array($id, $seen['own'], true)) {
                        // In the feed, or decided by this phase already (a resumed step's row).
                        continue;
                    }
                    $row = $this->decide($job, $t, $m, $candidate, $m['fromSeq'] + $m['rows'] * $block + $block - 1);
                    [$m, $counters] = self::tally($row, $m, $counters);
                    $m = $this->cascadeFor($t, $m, $row, $m['rows']);
                    ++$m['rows'];
                    if (! $save($m, $counters)) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                    }
                    ++$decided;
                    if (0 === $decided % self::FLUSH_EVERY) {
                        self::flush();
                    }
                    $cascaded = $this->cascade($job, $t, $m, $counters, $budget, $save);
                    [$m, $counters] = [$cascaded['m'], $cascaded['counters']];
                    if (! $cascaded['done'] || $budget->exhausted()) {
                        return ['done' => false] + $cascaded;
                    }
                }
                // The raw page decides the last one (fix round 1, I1), however many of its posts were candidates.
                $m['cursor'] = $page['last'];
                if (! $page['more']) {
                    $m['stage'] = 'done';
                    $m['cursor'] = 0;
                }
                self::flush();
                if (! $save($m, $counters)) {
                    return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                }
            }
            if ('done' !== $m['stage'] && $budget->exhausted()) {
                return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => false];
            }
        }

        return ['m' => $m, 'counters' => $counters, 'done' => true, 'stopped' => false];
    }

    /**
     * One page of the count stage (EmDash's `countStage`): tallies the candidates (`owned`) and the unseen ones whose
     * post is outside the Trash (`found`); refuses on a candidate from another saved source; at the end, the threshold.
     *
     * @param  array<string, mixed> $job
     * @param  State                $m
     * @param  array<string, int>   $counters
     * @return State
     */
    private function countPage(array $job, Template $t, array $m, array $counters): array
    {
        $owner = (string) $t->owner();
        if (0 === $m['cursor'] && 0 === $m['owned'] && 'trash' === self::action($t) && ! self::trashOn()) {
            return ['stage' => 'done', 'verdict' => 'refused', 'warning' => self::TRASH_OFF_WARNING] + $m;
        }
        $page = $this->candidates($job, $t, $m['cursor']);
        $source = JobSource::SOURCE === $job['sourceKind'] ? (string) $job['sourceRef'] : null;
        $refused = self::foreignRefusal($m, $owner, array_column($page['items'], 'source'), $source);
        if (null !== $refused) {
            return $refused;
        }
        $seen = $this->records->seen((int) $job['id'], $m['fromSeq'], $page['items']);
        foreach ($page['items'] as $candidate) {
            ++$m['owned'];
            // The status is the query's: no post is loaded to count it (fix round 1, I4).
            if (! in_array($candidate['id'], $seen['imported'], true) && 'trash' !== $candidate['status']) {
                ++$m['found'];
            }
        }
        $m['cursor'] = $page['last'];
        self::flush();
        if ($page['more']) {
            return $m;
        }
        $limit = $job['stats']['missingLimit'] ?? null;
        $maxPercent = is_array($limit) ? (int) ($limit['maxPercent'] ?? 0) : 0;
        $verdict = self::threshold(
            $m['found'],
            $m['owned'],
            (int) ($counters['created'] ?? 0),
            (bool) $job['dryRun'],
            $maxPercent,
            $owner,
        );
        $m['cursor'] = 0;
        $m['stage'] = $verdict['stage'];
        $m['verdict'] = $verdict['verdict'];
        if (null !== $verdict['warning']) {
            $m['warning'] = $verdict['warning'];
        }

        return $m;
    }

    /**
     * One page of candidates after the post `$after` (spec M10): the owner's posts of the template's type, unmarked,
     * written by no later job, with their status. `more` and `last` are the raw page's (EmDash's `hasMore` and cursor):
     * a page whose posts a later job wrote is no last page (fix round 1, I1).
     *
     * @param  array<string, mixed> $job
     * @return Page
     */
    private function candidates(array $job, Template $t, int $after): array
    {
        $w = $this->wpdb;
        $sql = $w->prepare(
            // @phpstan-ignore argument.type
            'SELECT p.ID AS id, p.post_status AS status, MAX(k.meta_value) AS skey, MAX(s.meta_value) AS source,'
            . " MAX(j.meta_value) AS job FROM {$w->posts} p"
            . " JOIN {$w->postmeta} o ON o.post_id = p.ID AND o.meta_key = %s AND o.meta_value = %s"
            . " JOIN {$w->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s"
            . " LEFT JOIN {$w->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s"
            . " LEFT JOIN {$w->postmeta} j ON j.post_id = p.ID AND j.meta_key = %s"
            . " LEFT JOIN {$w->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s"
            . " WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit') AND m.meta_id IS NULL"
            . ' AND p.ID > %d GROUP BY p.ID ORDER BY p.ID LIMIT %d',
            Migrator::META_OWNER,
            (string) $t->owner(),
            Migrator::META_KEY,
            Owner::META_SOURCE,
            Owner::META_JOB,
            Owner::META_MISSING,
            RecordWriter::hint($t),
            $after,
            self::PAGE,
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above, read fresh
        $rows = $w->get_results((string) $sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        $jobId = (int) $job['id'];
        $last = $after;
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            if (null !== $row['job'] && (int) $row['job'] > $jobId) {
                // Written by a later job: not this one's to judge (EmDash's `laterJob`).
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['skey'],
                'source' => null === $row['source'] || '' === $row['source'] ? null : (string) $row['source'],
                'status' => (string) $row['status'],
            ];
        }

        return ['items' => $out, 'more' => count($rows) >= self::PAGE, 'last' => $last];
    }

    /**
     * Counts a decided row on the job's counters, and `removed` on the phase (EmDash's `tally`).
     *
     * @param  State              $m
     * @param  array<string, int> $counters
     * @return array{0: State, 1: array<string, int>}
     */
    private static function tally(RecordRow $row, array $m, array $counters): array
    {
        $counter = $row->counter();
        if (null !== $counter) {
            $counters[$counter] = ($counters[$counter] ?? 0) + 1;
        }
        if ('removed' === $counter) {
            ++$m['removed'];
        }

        return [$m, $counters];
    }

    /**
     * Lets go of the posts and meta WordPress cached for the page (fix round 1, I4), as the first pass does.
     */
    private static function flush(): void
    {
        if (wp_cache_supports('flush_runtime')) {
            wp_cache_flush_runtime();
        }
    }

    /**
     * The rows a stopped step saved from the phase's next `seq` on (EmDash's `repair`, fix round 1, I2): each final
     * one is counted, each `writing` one settled (`settleWriting`), and `rows` moves past the last, so no row is
     * overwritten. With `$restart`, a `writing` row whose call did not land is decided again at its `seq`; without, it
     * is left for a resume, and the repair stops there.
     *
     * @param  array<string, mixed> $job
     * @param  State                $m
     * @param  array<string, int>   $counters
     * @return array{0: State, 1: array<string, int>}
     */
    private function repair(array $job, Template $t, array $m, array $counters, bool $restart): array
    {
        $block = self::block($job);
        foreach ($this->records->from((int) $job['id'], $m['fromSeq'] + $m['rows'] * $block) as $seq => $row) {
            if (RecordRow::WRITING === $row->status) {
                $row = $this->settleWriting($job, $t, $m, $seq, $row, $restart);
                if (null === $row) {
                    break;
                }
            }
            [$m, $counters] = self::tally($row, $m, $counters);
            $at = intdiv($seq - $m['fromSeq'], $block);
            if ($at >= $m['rows']) {
                // A parent removed before its step stopped: its children go next (parity slice 15).
                $m = $this->cascadeFor($t, $m, $row, $at);
                $m['rows'] = $at + 1;
            }
        }

        return [$m, $counters];
    }

    /**
     * Row seqs the act stage gives each parent it decides (parity slice 15): 1 for a job of a template without
     * children; for one with, `childSlots²`, room for the children a parent takes along before the parent's own row.
     *
     * @param array<string, mixed> $job
     */
    public static function block(array $job): int
    {
        $slots = max(1, (int) ($job['stats']['childSlots'] ?? 1));

        return 1 === $slots ? 1 : $slots * $slots;
    }

    /**
     * The state with the cascade of the parent the row `$row` decided at block `$at`, when it removed the parent (a
     * dry run: plans to) and a child map's children go with it (template-format.md §13.4).
     *
     * @param  State $m
     * @return State
     */
    private function cascadeFor(Template $t, array $m, RecordRow $row, int $at): array
    {
        $removes = RecordRow::REMOVED === $row->status
            || (RecordRow::PLANNED === $row->status && in_array($row->action, ['trash', 'unpublish'], true));
        if (! $removes || null !== $row->childMap || null === $row->entityId || null === $row->sourceKey) {
            return $m;
        }
        if ([] === ChildMissing::cascadeMaps($t, self::action($t))) {
            return $m;
        }
        $m['cascade'] = ['block' => $at, 'id' => $row->entityId, 'key' => $row->sourceKey, 'next' => 0];

        return $m;
    }

    /**
     * The children of the parent `cascade` names (template-format.md §13.4 "With its parent"), each linked to it
     * through a map whose children go, decided with the milder of the parent's and the map's action, one row each from
     * the parent's block's start; they count toward neither the parent's threshold nor a map's. A child decided
     * already (a stopped step's row) is passed over. Stops when the budget is spent, with `cascade` kept for the next
     * step.
     *
     * @param  array<string, mixed>                                    $job
     * @param  State                                                   $m
     * @param  array<string, int>                                      $counters
     * @param  Closure(array<string, mixed>, array<string, int>): bool $save
     * @return array{m: State, counters: array<string, int>, done: bool, stopped: bool}
     */
    private function cascade(
        array $job,
        Template $t,
        array $m,
        array $counters,
        ImportBudget $budget,
        Closure $save
    ): array {
        if (! isset($m['cascade'])) {
            return ['m' => $m, 'counters' => $counters, 'done' => true, 'stopped' => false];
        }
        [$m, $counters] = $this->repairCascade($job, $t, $m, $counters, true);
        $c = $m['cascade'] ?? ['block' => 0, 'id' => 0, 'key' => '', 'next' => 0];
        $jobId = (int) $job['id'];
        $block = self::block($job);
        $start = $m['fromSeq'] + $c['block'] * $block;
        $end = $start + $block - 1;
        foreach (ChildMissing::cascadeMaps($t, self::action($t)) as $name => $action) {
            $child = $t->child($name);
            $after = 0;
            do {
                $page = $this->linkedChildren($job, $child, $name, $c['id'], $after);
                $keys = array_column($page['items'], 'key');
                $decided = $this->records->childKeys($jobId, $name, $start, $end, $keys);
                // A child the feed listed (under another parent, its write failed) stays (review Minor 2).
                $imported = $this->records->childKeys($jobId, $name, 0, (int) $m['fromSeq'], $keys);
                foreach ($page['items'] as $candidate) {
                    $key = $candidate['key'];
                    $listed = in_array($key, $decided, true) || in_array($key, $imported, true);
                    if ($listed || $start + $c['next'] >= $end) {
                        continue;
                    }
                    $row = $this->decide($job, $child, $m, $candidate, $start + $c['next'], [
                        'map' => $name,
                        'parentKey' => $c['key'],
                        'parentId' => $c['id'],
                        'action' => $action,
                    ]);
                    [$m, $counters] = self::tally($row, $m, $counters);
                    ++$c['next'];
                    $m['cascade'] = $c;
                    if (! $save($m, $counters)) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                    }
                    if ($budget->exhausted()) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => false];
                    }
                }
                $after = $page['last'];
            } while ($page['more']);
        }
        unset($m['cascade']);
        if (! $save($m, $counters)) {
            return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
        }

        return ['m' => $m, 'counters' => $counters, 'done' => true, 'stopped' => false];
    }

    /**
     * The cascade's rows a stopped step saved past its `next`: counted, settled, never overwritten (as `repair()`).
     *
     * @param  array<string, mixed> $job
     * @param  State                $m
     * @param  array<string, int>   $counters
     * @return array{0: State, 1: array<string, int>}
     */
    private function repairCascade(array $job, Template $t, array $m, array $counters, bool $restart): array
    {
        if (! isset($m['cascade'])) {
            return [$m, $counters];
        }
        $c = $m['cascade'];
        $block = self::block($job);
        $start = $m['fromSeq'] + $c['block'] * $block;
        $maps = ChildMissing::cascadeMaps($t, self::action($t));
        foreach ($this->records->from((int) $job['id'], $start + $c['next']) as $seq => $row) {
            if ($seq >= $start + $block - 1) {
                break;
            }
            $map = (string) $row->childMap;
            if (RecordRow::WRITING === $row->status && isset($maps[$map])) {
                $child = ['map' => $map, 'parentKey' => $c['key'], 'parentId' => $c['id'], 'action' => $maps[$map]];
                $row = $this->settleWriting($job, $t->child($map), $m, $seq, $row, $restart, $child);
                if (null === $row) {
                    break;
                }
            }
            [$m, $counters] = self::tally($row, $m, $counters);
            $c['next'] = max($c['next'], $seq + 1 - $start);
        }
        $m['cascade'] = $c;

        return [$m, $counters];
    }

    /**
     * One page of the children the map linked to the parent post, after the post `$after` (template-format.md §13.4):
     * posts of the map's type whose link names the map and the parent, unmarked, outside the Trash, written by no
     * later job.
     *
     * @param  array<string, mixed> $job
     * @return Page
     */
    public function linkedChildren(array $job, Template $child, string $map, int $parentId, int $after): array
    {
        $w = $this->wpdb;
        $sql = $w->prepare(
            // @phpstan-ignore argument.type
            'SELECT p.ID AS id, p.post_status AS status, MAX(k.meta_value) AS skey, MAX(j.meta_value) AS job'
            // The lookup key finds the parent's links through the meta_key index (review I3); the link confirms it.
            . " FROM {$w->postmeta} f"
            . " JOIN {$w->posts} p ON p.ID = f.post_id"
            . " JOIN {$w->postmeta} l ON l.post_id = p.ID AND l.meta_key = %s AND l.meta_value = %s"
            . " JOIN {$w->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s"
            . " LEFT JOIN {$w->postmeta} j ON j.post_id = p.ID AND j.meta_key = %s"
            . " LEFT JOIN {$w->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s"
            . " WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit', 'trash')"
            . ' AND m.meta_id IS NULL'
            . ' AND f.meta_key = %s AND p.ID > %d GROUP BY p.ID ORDER BY p.ID LIMIT %d',
            Owner::META_PARENT,
            Owner::parentLink($map, $parentId),
            Migrator::META_KEY,
            Owner::META_JOB,
            Owner::META_MISSING,
            RecordWriter::hint($child),
            Owner::linkKey(Owner::parentLink($map, $parentId)),
            $after,
            self::PAGE,
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above, read fresh
        $rows = $w->get_results((string) $sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        $last = $after;
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            if (null !== $row['job'] && (int) $row['job'] > (int) $job['id']) {
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['skey'],
                'source' => null,
                'status' => (string) $row['status'],
            ];
        }

        return ['items' => $out, 'more' => count($rows) >= self::PAGE, 'last' => $last];
    }

    /**
     * Settles a stopped job's phase before it ends, cancelled, or is rolled back (EmDash's `settleStopped`): the rows a
     * lost save left out are counted and their `writing` rows settled, so a removal that landed always carries its
     * mark and its journal's written state. Nothing is decided anew.
     *
     * @param  array<string, mixed> $job
     * @param  State                $m
     * @param  array<string, int>   $counters
     * @return array{0: State, 1: array<string, int>, 2: bool} The state, the counters, and whether they moved.
     */
    public function settle(array $job, Template $t, array $m, array $counters): array
    {
        $before = $m;
        [$m, $counters] = $this->repairCascade($job, $t, $m, $counters, false);
        [$m, $counters] = $this->repair($job, $t, $m, $counters, false);

        return [$m, $counters, $m !== $before];
    }

    /**
     * A `writing` row a stopped step left (EmDash's `settleWriting`), by what the post shows: marked by this job (a
     * stop after the mark), the row is finished, the hook fired again; the action shown and unmarked (a stop after the
     * call), it is finished; gone, marked by another job, or unmarked and written by a later job since or owned by
     * another template now (EmDash's `isCandidate`), `missing_unverified`, its journal row kept for a rollback;
     * the call not landed, decided again with `$restart` (its journal row dropped), else null, left for a resume. A
     * child's row (parity slice 15) is settled with its map's template and the action it was decided with.
     *
     * @param array<string, mixed> $job
     * @param State                $m
     * @param Child|null           $child
     */
    public function settleWriting(
        array $job,
        Template $t,
        array $m,
        int $seq,
        RecordRow $row,
        bool $restart,
        ?array $child = null
    ): ?RecordRow {
        /** @var Child|null $child */
        $jobId = (int) $job['id'];
        $id = (int) $row->entityId;
        $key = (string) $row->sourceKey;
        $action = $child['action'] ?? self::action($t);
        $post = $id > 0 ? get_post($id) : null;
        $mark = $post instanceof WP_Post ? Owner::mark($id) : null;
        // Unmarked, and since written by a later job or taken by another owner (EmDash's `isCandidate`; spec I18). A
        // child has no owner: its link names its parent instead.
        $later = null === $mark && $post instanceof WP_Post && (
            (int) get_post_meta($id, Owner::META_JOB, true) > $jobId
            || (null === $child && (string) get_post_meta($id, Migrator::META_OWNER, true) !== (string) $t->owner())
        );
        if (! $post instanceof WP_Post || (null !== $mark && $mark['jobId'] !== $jobId) || $later) {
            $unverified = self::named(new RecordRow(RecordRow::CONFLICT, $key, $id > 0 ? $id : null, $action, [], [
                ['code' => 'missing_unverified', 'message' => self::UNVERIFIED_MESSAGE],
            ]), $child);
            $this->records->put($jobId, $seq, $unverified);
            return $unverified;
        }
        if (null !== $mark || self::shows($post, $action)) {
            return $this->finish($job, $t, $seq, $id, $key, $action, true, $row->changes, $child);
        }
        if (! $restart) {
            return null;
        }
        $this->journal->drop($jobId, $t, $key);
        $candidate = ['id' => $id, 'key' => $key, 'source' => null, 'status' => ''];

        return $this->decide($job, $t, $m, $candidate, $seq, $child);
    }

    /**
     * The row with a child's names (template-format.md §13.3): its map and its parent's key.
     *
     * @param Child|null $child
     */
    private static function named(RecordRow $row, ?array $child): RecordRow
    {
        if (null !== $child) {
            $row->childMap = $child['map'];
            $row->parentKey = $child['parentKey'];
        }

        return $row;
    }

    /**
     * Decides an unseen candidate and saves its row at `$seq` (EmDash's `decideNew`); a real run's removal is
     * journalled first (spec M13). The row names the post even when it is gone, so a resumed step knows it decided it.
     *
     * A child (parity slice 15, `$child`) is decided with its map's template (`$t`) and the action it is given, under
     * no count (its parent's threshold, or its map's, governs it); its rows name its map and parent, and its hook the
     * parent post. A child found gone or in the Trash loses its link, so it stops being its map's child (review I3).
     *
     * @param array<string, mixed> $job
     * @param State                $m
     * @param Candidate            $candidate
     * @param Child|null           $child
     */
    public function decide(
        array $job,
        Template $t,
        array $m,
        array $candidate,
        int $seq,
        ?array $child = null
    ): RecordRow {
        $jobId = (int) $job['id'];
        $id = $candidate['id'];
        $key = $candidate['key'];
        $action = $child['action'] ?? self::action($t);
        $post = get_post($id);
        // A cascaded child counts toward no tally; the child step's act stage is capped at what it counted (`cap`).
        $code = $this->verdict($t, $post, $action, $m, null !== $child && true !== ($child['cap'] ?? false));
        if (null !== $code) {
            if (null !== $child && 'missing_gone' === $code && $post instanceof WP_Post && ! $job['dryRun']) {
                delete_post_meta($id, Owner::META_PARENT);
            }
            $row = self::named(new RecordRow(RecordRow::UNCHANGED, $key, $id, null, [], [], [
                ['code' => $code, 'message' => self::MESSAGES[$code]],
            ]), $child);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        /** @var WP_Post $post */
        $changes = [[
            'field' => 'status',
            'before' => $post->post_status,
            'after' => 'trash' === $action ? 'trashed' : 'draft',
        ]];
        if ($job['dryRun']) {
            $row = self::named(new RecordRow(RecordRow::PLANNED, $key, $id, $action, $changes), $child);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        if (EditLock::holder($id) > 0) {
            $row = self::named(new RecordRow(RecordRow::LOCKED, $key, $id, $action, [], [
                ['code' => 'locked', 'message' => self::LOCKED_MESSAGE],
            ]), $child);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        $refused = $this->journal->begin($jobId, $seq, $t, $key, $id, Journal::REMOVE, $child['parentKey'] ?? null);
        if (null !== $refused) {
            $row = self::named(new RecordRow(RecordRow::FAILED, $key, $id, $action, [], [$refused]), $child);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        $this->records->put($jobId, $seq, self::named(
            new RecordRow(RecordRow::WRITING, $key, $id, $action, $changes),
            $child,
        ));
        try {
            $error = self::send($id, $action);
        } catch (Throwable $e) {
            // A listener of WordPress's own hooks threw: the call may have landed.
            $now = get_post($id);
            if (! $now instanceof WP_Post || ! self::shows($now, $action)) {
                $this->journal->drop($jobId, $t, $key);
                $row = self::named(new RecordRow(RecordRow::FAILED, $key, $id, $action, [], [
                    ['code' => 'missing_blocked', 'message' => 'Not changed: a plugin failed: ' . $e->getMessage()],
                ]), $child);
                $this->records->put($jobId, $seq, $row);
                return $row;
            }
            $error = null;
        }
        if (null !== $error) {
            // No call landed: the write-ahead row goes (EmDash's `dropJournal`), so a rollback never lists it.
            $this->journal->drop($jobId, $t, $key);
            $row = self::named(new RecordRow(RecordRow::FAILED, $key, $id, $action, [], [
                ['code' => 'missing_blocked', 'message' => 'Not changed: a plugin refused: ' . $error],
            ]), $child);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }

        return $this->finish($job, $t, $seq, $id, $key, $action, get_post($id) instanceof WP_Post, $changes, $child);
    }

    /**
     * The verdict table of spec M12, in its order; null acts.
     *
     * @param State $m
     */
    private function verdict(Template $t, ?WP_Post $post, string $action, array $m, bool $child = false): ?string
    {
        if (! $post instanceof WP_Post || 'trash' === $post->post_status) {
            return 'missing_gone';
        }
        if ($this->edited($t, $post)) {
            return 'missing_edited';
        }
        if (in_array($post->post_status, ['future', 'pending'], true)) {
            return 'missing_pending';
        }
        if ('unpublish' === $action && 'publish' !== $post->post_status) {
            return 'missing_not_live';
        }

        // A cascaded child counts toward no tally of this phase (template-format.md §13.4).
        return ! $child && $m['removed'] >= $m['found'] ? 'missing_over_count' : null;
    }

    /**
     * Whether the post changed since the import last wrote it (spec M12): no written state, or any mapping, its
     * status or its modified time differs from it.
     */
    private function edited(Template $t, WP_Post $post): bool
    {
        $written = Owner::written('post', $post->ID);
        if (null === $written) {
            return true;
        }
        if (
            ($written[Owner::STATUS] ?? null) !== $post->post_status
            || ($written[Owner::MODIFIED] ?? null) !== $post->post_modified_gmt
        ) {
            return true;
        }
        $names = array_values(array_filter(
            array_map('strval', array_keys($written)),
            // An unconfirmed name is none the import wrote: a post's edit shows in `@modified` (EmDash reads the rev).
            static fn (string $n): bool => ! str_starts_with($n, '@') && Owner::UNCONFIRMED !== $written[$n],
        ));
        foreach ($this->planner->held($t, $post->ID, $names) as $name => $fp) {
            if ($fp !== $written[$name]) {
                return true;
            }
        }

        return false;
    }

    /**
     * The call (spec M13): null once the post is in the Trash (or deleted) or a draft; the refusal otherwise.
     */
    /**
     * `wp_trash_post()`, whose result is whatever a `pre_trash_post` filter returns, a `WP_Error` included.
     */
    private static function trashPost(int $id): mixed
    {
        return wp_trash_post($id);
    }

    private static function send(int $id, string $action): ?string
    {
        if ('trash' === $action) {
            $trashed = self::trashPost($id);
            if ($trashed instanceof WP_Post || ! get_post($id) instanceof WP_Post) {
                return null;
            }
            // A `pre_trash_post` filter may say why it refused with a WP_Error.
            $why = $trashed instanceof WP_Error ? $trashed->get_error_message() : null;
            // An empty message says nothing (review Minor 9).
            return null === $why || '' === trim($why) ? 'WordPress did not move the post to the Trash' : $why;
        }

        return RecordWriter::setStatus($id, 'draft');
    }

    /**
     * After the call: the job and the journal's written state on the post, then the mark (so a marked post always has
     * the written state a rollback needs, fix round 1, I2), the hook, and the `removed` row. Run again for a stopped
     * step's row, it fires the hook again: at least once for each removal.
     *
     * @param array<string, mixed>                                    $job
     * @param list<array{field: string, before: mixed, after: mixed}> $changes
     * @param Child|null                                              $child
     */
    private function finish(
        array $job,
        Template $t,
        int $seq,
        int $id,
        string $key,
        string $action,
        bool $exists,
        array $changes,
        ?array $child = null
    ): RecordRow {
        $jobId = (int) $job['id'];
        $warnings = [];
        $fired = $action;
        if ($exists) {
            update_post_meta($id, Owner::META_JOB, (string) $jobId);
            $written = 'unpublish' === $action ? Owner::written('post', $id) : null;
            if (null !== $written) {
                // The phase's own unpublish saved the post: its status and modified time are the import's, so the key
                // coming back finds it unmoved (EmDash keeps the rev after its unpublish).
                clean_post_cache($id);
                update_post_meta($id, Owner::META_WRITTEN, array_merge($written, Owner::postState($id)));
            }
            $this->journal->wrote($jobId, $t, $key, $id);
            if (null === Owner::mark($id)) {
                Owner::setMark($id, $jobId, $action);
            }
        } else {
            $fired = 'delete';
            $warnings[] = ['code' => 'missing_deleted', 'message' => self::DELETED_MESSAGE];
        }
        $failed = Hooks::recordRemoved($id, [
            'entity' => 'post',
            'action' => $fired,
            'job_id' => $jobId,
            'template_id' => (string) $job['templateId'],
            'schedule_id' => $job['scheduleId'],
            'owner' => (string) $t->owner(),
            'key' => $key,
            'changes' => $changes,
        ] + (null === $child ? [] : ['parent_id' => $child['parentId']]));
        if (null !== $failed) {
            $warnings[] = $failed;
        }
        $row = self::named(new RecordRow(RecordRow::REMOVED, $key, $id, $action, $changes, [], $warnings), $child);
        $this->records->put($jobId, $seq, $row);

        return $row;
    }

    /**
     * Whether the post shows the action already (a killed step's call landed).
     */
    private static function shows(WP_Post $post, string $action): bool
    {
        return 'trash' === $action ? 'trash' === $post->post_status : 'draft' === $post->post_status;
    }

    /**
     * The template's `rules.missing.action`.
     */
    public static function action(Template $t): string
    {
        $missing = $t->rules()['missing'] ?? [];

        return is_array($missing) && 'unpublish' === ($missing['action'] ?? null) ? 'unpublish' : 'trash';
    }

    /**
     * Whether `wp_trash_post()` moves a post to the Trash, rather than deleting it (spec M14).
     */
    private static function trashOn(): bool
    {
        return ! defined('EMPTY_TRASH_DAYS') || 0 !== (int) EMPTY_TRASH_DAYS;
    }
}
