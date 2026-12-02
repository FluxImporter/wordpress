<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Storage\Database\Migrator;
use FluxImporter\Template\Template;
use WP_Post;
use wpdb;

/**
 * The missing phase (EmDash's `engine/missing.ts`; parity slice 8, spec M8-M16): after a completed first pass of an
 * import whose template has `rules.missing`, the owner's posts of the template's type that no first-pass record had
 * are counted against `maxPercent` (the count stage), then moved to the Trash or unpublished (the act stage), each one
 * journalled first, marked after, and announced through `flux_importer/record_removed`.
 *
 * The phase's state is the job's `stats.missing`: `{stage, fromSeq, cursor, owned, found, rows, removed, verdict,
 * warning?}`.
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
 *     warning?: string
 * }
 * @phpstan-type Candidate array{id: int, key: string, source: ?string}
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

    public static function unkeyedWarning(int $unkeyed): string
    {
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
        $how = sprintf(
            'Check the feed, then import it again with the job option missing: { maxPercent: %d } to apply it (with '
            . 'force: true for an unchanged URL source).',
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
     * Why the feed this job read may not be the whole feed, so the phase is skipped (spec M9), or null: the job's
     * `stats.partialFeed`, which nothing sets yet. Paging (`partial_feed`), `minRecords` and `onlyKey` answer here
     * when they arrive.
     *
     * @param array<string, mixed> $job
     */
    public static function wholeFeed(array $job): ?string
    {
        $partial = $job['stats']['partialFeed'] ?? null;

        return is_string($partial) && '' !== $partial ? $partial : null;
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
        while ('done' !== $m['stage']) {
            if ('count' === $m['stage']) {
                $m = $this->countPage($job, $t, $m, $counters);
                if (! $save($m, $counters)) {
                    return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                }
            } else {
                $page = $this->candidates($job, $t, $m['cursor']);
                if ([] === $page) {
                    $m['stage'] = 'done';
                    $m['cursor'] = 0;
                    if (! $save($m, $counters)) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                    }
                    break;
                }
                $seen = $this->records->seen((int) $job['id'], $m['fromSeq'], array_column($page, 'key'));
                foreach ($page as $candidate) {
                    $m['cursor'] = $candidate['id'];
                    if (in_array($candidate['key'], $seen, true)) {
                        continue;
                    }
                    $row = $this->decide($job, $t, $m, $candidate);
                    $counter = $row->counter();
                    if (null !== $counter) {
                        $counters[$counter] = ($counters[$counter] ?? 0) + 1;
                    }
                    if ('removed' === $counter) {
                        ++$m['removed'];
                    }
                    ++$m['rows'];
                    if (! $save($m, $counters)) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => true];
                    }
                    if ($budget->exhausted()) {
                        return ['m' => $m, 'counters' => $counters, 'done' => false, 'stopped' => false];
                    }
                }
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
        foreach ($page as $candidate) {
            if (null !== $candidate['source'] && $candidate['source'] !== $source) {
                return [
                    'stage' => 'done',
                    'cursor' => 0,
                    'owned' => 0,
                    'found' => 0,
                    'verdict' => 'refused',
                    'warning' => self::foreignWarning($owner, $candidate['source']),
                ] + $m;
            }
        }
        $seen = $this->records->seen((int) $job['id'], $m['fromSeq'], array_column($page, 'key'));
        foreach ($page as $candidate) {
            ++$m['owned'];
            if (! in_array($candidate['key'], $seen, true) && 'trash' !== get_post_status($candidate['id'])) {
                ++$m['found'];
            }
            $m['cursor'] = $candidate['id'];
        }
        if (count($page) >= self::PAGE) {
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
     * written by no later job.
     *
     * @param  array<string, mixed> $job
     * @return list<Candidate>
     */
    private function candidates(array $job, Template $t, int $after): array
    {
        $w = $this->wpdb;
        $sql = $w->prepare(
            // @phpstan-ignore argument.type
            "SELECT p.ID AS id, k.meta_value AS skey, s.meta_value AS source, j.meta_value AS job FROM {$w->posts} p"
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
        $out = [];
        $jobId = (int) $job['id'];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (null !== $row['job'] && (int) $row['job'] > $jobId) {
                // Written by a later job: not this one's to judge (EmDash's `laterJob`).
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'key' => (string) $row['skey'],
                'source' => null === $row['source'] || '' === $row['source'] ? null : (string) $row['source'],
            ];
        }
        if ([] === $out && is_array($rows) && count($rows) >= self::PAGE) {
            // A whole page of later jobs' posts: go on from its last one.
            $last = end($rows);
            return $this->candidates($job, $t, (int) $last['id']);
        }

        return $out;
    }

    /**
     * Decides an unseen candidate and saves its row at the phase's next `seq` (EmDash's `decideNew`); a real run's
     * removal is journalled first (spec M13).
     *
     * @param array<string, mixed> $job
     * @param State                $m
     * @param Candidate            $candidate
     */
    private function decide(array $job, Template $t, array $m, array $candidate): RecordRow
    {
        $jobId = (int) $job['id'];
        $seq = $m['fromSeq'] + $m['rows'];
        $id = $candidate['id'];
        $key = $candidate['key'];
        $action = self::action($t);
        $prior = $this->records->find($jobId, $seq);
        if (null !== $prior && RecordRow::WRITING !== $prior->status && $prior->entityId === $id) {
            // Decided before a step was killed, its state not saved yet.
            return $prior;
        }
        $resuming = null !== $prior && RecordRow::WRITING === $prior->status && $prior->entityId === $id;
        $post = get_post($id);
        if ($resuming && (! $post instanceof WP_Post || self::shows($post, $action))) {
            // The killed step's call landed: finish it.
            return $this->finish($job, $t, $seq, $id, $key, $action, $post instanceof WP_Post, (array) $prior->changes);
        }
        $code = $this->verdict($t, $post, $action, $m);
        if (null !== $code) {
            $row = new RecordRow(RecordRow::UNCHANGED, $key, $post instanceof WP_Post ? $id : null, null, [], [], [
                ['code' => $code, 'message' => self::MESSAGES[$code]],
            ]);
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
            $row = new RecordRow(RecordRow::PLANNED, $key, $id, $action, $changes);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        if (self::lockedBy($id) > 0) {
            $row = new RecordRow(RecordRow::LOCKED, $key, $id, $action, [], [
                ['code' => 'locked', 'message' => self::LOCKED_MESSAGE],
            ]);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        $refused = $this->journal->begin($jobId, $seq, $t, $key, $id, Journal::REMOVE);
        if (null !== $refused) {
            $row = new RecordRow(RecordRow::FAILED, $key, $id, $action, [], [$refused]);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }
        $this->records->put($jobId, $seq, new RecordRow(RecordRow::WRITING, $key, $id, $action, $changes));
        $error = self::send($id, $action);
        if (null !== $error) {
            $row = new RecordRow(RecordRow::FAILED, $key, $id, $action, [], [
                ['code' => 'missing_blocked', 'message' => 'Not changed: a plugin refused: ' . $error],
            ]);
            $this->records->put($jobId, $seq, $row);
            return $row;
        }

        return $this->finish($job, $t, $seq, $id, $key, $action, get_post($id) instanceof WP_Post, $changes);
    }

    /**
     * The verdict table of spec M12, in its order; null acts.
     *
     * @param State $m
     */
    private function verdict(Template $t, ?WP_Post $post, string $action, array $m): ?string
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

        return $m['removed'] >= $m['found'] ? 'missing_over_count' : null;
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
            static fn (string $n): bool => ! str_starts_with($n, '@'),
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
    private static function send(int $id, string $action): ?string
    {
        if ('trash' === $action) {
            $trashed = wp_trash_post($id);
            if ($trashed instanceof WP_Post || ! get_post($id) instanceof WP_Post) {
                return null;
            }
            return 'WordPress did not move the post to the Trash';
        }

        return RecordWriter::setStatus($id, 'draft');
    }

    /**
     * After the call: the mark and the job on the post, the journal's written state, the hook, and the `removed` row.
     *
     * @param array<string, mixed>                                    $job
     * @param list<array{field: string, before: mixed, after: mixed}> $changes
     */
    private function finish(
        array $job,
        Template $t,
        int $seq,
        int $id,
        string $key,
        string $action,
        bool $exists,
        array $changes
    ): RecordRow {
        $jobId = (int) $job['id'];
        $warnings = [];
        $fired = $action;
        if ($exists) {
            Owner::setMark($id, $jobId, $action);
            update_post_meta($id, Owner::META_JOB, (string) $jobId);
            $this->journal->wrote($jobId, $t, $key, $id);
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
        ]);
        if (null !== $failed) {
            $warnings[] = $failed;
        }
        $row = new RecordRow(RecordRow::REMOVED, $key, $id, $action, $changes, [], $warnings);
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

    /**
     * The user holding the post's edit lock, or 0.
     */
    private static function lockedBy(int $id): int
    {
        require_once ABSPATH . 'wp-admin/includes/post.php';
        $user = wp_check_post_lock($id);

        return false === $user ? 0 : (int) $user;
    }
}
