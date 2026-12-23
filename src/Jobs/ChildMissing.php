<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Template\Template;

/**
 * The child step (template-format.md §13.4, EmDash's `enterChildStep` and `childStepPass`; parity slice 15): after the
 * missing phase, or a first pass that had none, each map whose children leave (`missing` `unpublish` or `trash`) has
 * the children it linked to the parents the job read, and that the feed no longer lists under them, counted against
 * its `maxPercent` (the count stage), then removed as the missing phase removes a post (the act stage).
 *
 * Which parents: each parent row of the first pass that wrote or matched its post and whose record read the map
 * (`RecordRow::$children`); a parent one of whose children of the map had no key is passed over, with the job warning
 * `KEYLESS_CHILD_WARNING`. A map no record listed a child of removes nothing (`emptyMapWarning()`).
 *
 * The step's state is the job's `stats.childMissing`: `{stage, map, fromSeq, readEnd, rows, nextSeq, at, linked,
 * found, removed, refused}`. `map` is the index of the map in `removingMaps()`; `nextSeq` the next parent row to read;
 * `at` where the count stopped among a parent's children (review I3: a parent may have many). Its rows follow every
 * other row of the job, from `fromSeq`.
 *
 * @phpstan-type Step array{
 *     stage: string,
 *     map: int,
 *     fromSeq: int,
 *     readEnd: int,
 *     rows: int,
 *     nextSeq: int,
 *     at: array{after: int, linked: int, found: int}|null,
 *     linked: int,
 *     found: int,
 *     removed: int,
 *     refused: list<string>
 * }
 * @phpstan-type Result array{c: Step, counters: array<string, int>, done: bool, stopped: bool}
 */
final class ChildMissing
{
    /** A child map's `maxPercent` when it sets none (§13.4, EmDash's `CHILD_MAX_PERCENT`). */
    public const MAX_PERCENT = 25;

    public const KEYLESS_WARNING = 'Children of some records were left as they are because a child had no key';

    /** Parent rows read a query. */
    private const PARENTS = 100;

    private const STRENGTH = ['leave' => 0, 'unpublish' => 1, 'trash' => 2];

    public function __construct(
        private readonly RecordRepository $records,
        private readonly Missing $missing
    ) {
    }

    /**
     * The job warning of a map no record listed a child of (§13.4 "An empty map").
     */
    public static function emptyMapWarning(string $map): string
    {
        return sprintf('No record listed any %s, so none were removed', $map);
    }

    /**
     * The maps whose children leave, in template order, with their action (EmDash's `removingMaps`).
     *
     * @return array<string, string>
     */
    public static function removingMaps(Template $t): array
    {
        $out = [];
        foreach ($t->children() as $name => $map) {
            $missing = $map['missing'] ?? 'leave';
            if ('unpublish' === $missing || 'trash' === $missing) {
                $out[$name] = $missing;
            }
        }

        return $out;
    }

    /**
     * The cascade's action for each map (§13.4 "With its parent", EmDash's `milder`): the milder of the parent's
     * action and the map's `missing`, in the order leave < unpublish < trash; a map that leaves its children is out.
     *
     * @return array<string, string>
     */
    public static function cascadeMaps(Template $t, string $parentAction): array
    {
        $out = [];
        foreach ($t->children() as $name => $map) {
            $action = self::milder($parentAction, is_string($map['missing'] ?? null) ? $map['missing'] : 'leave');
            if (null !== $action) {
                $out[$name] = $action;
            }
        }

        return $out;
    }

    /**
     * The milder of two actions, or null for `leave`.
     */
    public static function milder(string $parent, string $map): ?string
    {
        $own = self::STRENGTH[$map] ?? 0;
        $action = $own < (self::STRENGTH[$parent] ?? 0) ? $map : $parent;

        return 'leave' === $action ? null : $action;
    }

    /**
     * The step's state as it starts, its rows from `$fromSeq`; `$readEnd` is where the first pass's rows end.
     *
     * @return Step
     */
    public static function start(int $fromSeq, int $readEnd): array
    {
        return [
            'stage' => 'count',
            'map' => 0,
            'fromSeq' => $fromSeq,
            'readEnd' => $readEnd,
            'rows' => 0,
            'nextSeq' => 0,
            'at' => null,
            'linked' => 0,
            'found' => 0,
            'removed' => 0,
            'refused' => [],
        ];
    }

    /**
     * Whether a stopped job has the step's work to settle: a real import in its act stage.
     *
     * @param array<string, mixed> $job
     */
    public static function settles(array $job): bool
    {
        return 'import' === ($job['kind'] ?? 'import') && ! $job['dryRun']
            && 'act' === ($job['stats']['childMissing']['stage'] ?? null);
    }

    /**
     * Steps the step until it is done, the budget is spent, or `$save` fails. `$save` keeps the state, the counters
     * and the job's warnings after each parent counted and each child decided, so one step's work stays bounded
     * (review I2): the budget is checked after each.
     *
     * @param  array<string, mixed>                                                  $job
     * @param  Step                                                                  $c
     * @param  array<string, int>                                                    $counters
     * @param  Closure(array<string, mixed>, array<string, int>, list<string>): bool $save
     * @return Result
     */
    public function run(
        array $job,
        Template $t,
        array $c,
        array $counters,
        ImportBudget $budget,
        Closure $save
    ): array {
        $warnings = array_values(array_map('strval', (array) $job['warnings']));
        $warn = static function (string $warning) use (&$warnings): void {
            if (! in_array($warning, $warnings, true)) {
                $warnings[] = $warning;
            }
        };
        $maps = array_keys(self::removingMaps($t));
        $listed = array_map('strval', (array) ($job['stats']['childListed'] ?? []));
        $repaired = false;
        while ('done' !== $c['stage']) {
            $name = $maps[$c['map']] ?? null;
            if (null === $name) {
                $c['stage'] = 'done';
                break;
            }
            $fresh = 'count' === $c['stage'] && 0 === $c['nextSeq'] && null === $c['at'];
            if ($fresh && ! in_array($name, $listed, true)) {
                $warn(self::emptyMapWarning($name));
                $c = self::nextMap($c);
                continue;
            }
            if ('act' === $c['stage'] && ! $repaired) {
                [$c, $counters] = $this->repair($job, $t, $c, $counters, true);
                $repaired = true;
            }
            $result = 'count' === $c['stage']
                ? $this->count($job, $t, $c, $name, $counters, $budget, $save, $warn, $warnings)
                : $this->act($job, $t, $c, $name, $counters, $budget, $save, $warn, $warnings);
            [$c, $counters] = [$result['c'], $result['counters']];
            if (! $save($c, $counters, $warnings)) {
                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => true];
            }
            if ($result['stopped'] || ! $result['done']) {
                return $result;
            }
            if ('done' !== $c['stage'] && $budget->exhausted()) {
                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => false];
            }
        }
        if (! $save($c, $counters, $warnings)) {
            return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => true];
        }

        return ['c' => $c, 'counters' => $counters, 'done' => true, 'stopped' => false];
    }

    /**
     * Settles a stopped job's act stage before it ends cancelled or is rolled back (as `Missing::settle()`).
     *
     * @param  array<string, mixed> $job
     * @param  Step                 $c
     * @param  array<string, int>   $counters
     * @return array{0: Step, 1: array<string, int>, 2: bool}
     */
    public function settle(array $job, Template $t, array $c, array $counters): array
    {
        $before = $c;
        [$c, $counters] = $this->repair($job, $t, $c, $counters, false);

        return [$c, $counters, $c !== $before];
    }

    /**
     * The count stage of a map (§13.4 "The threshold"): for each parent, its linked children (`linked`) and those of
     * them the feed no longer lists under a parent read (`found`). Only children whose post exists outside the Trash
     * are candidates, so a child someone deleted or trashed stops counting (review I3). At the end, the threshold:
     * past `maxPercent` the map is refused with the job warning, and its children are left.
     *
     * @param  array<string, mixed>                                                  $job
     * @param  Step                                                                  $c
     * @param  array<string, int>                                                    $counters
     * @param  Closure(array<string, mixed>, array<string, int>, list<string>): bool $save
     * @param  Closure(string): void                                                 $warn
     * @param  list<string>                                                          $warnings
     * @return Result
     */
    private function count(
        array $job,
        Template $t,
        array $c,
        string $name,
        array $counters,
        ImportBudget $budget,
        Closure $save,
        Closure $warn,
        array &$warnings
    ): array {
        $jobId = (int) $job['id'];
        $child = $t->child($name);
        while (true) {
            $parents = $this->records->parentsReading($jobId, $name, $c['nextSeq'], $c['readEnd'], self::PARENTS);
            foreach ($parents as $parent) {
                if ('keyless' === ($parent->children[$name] ?? null)) {
                    $warn(self::KEYLESS_WARNING);
                } elseif (null !== $parent->entityId) {
                    $at = $c['at'] ?? ['after' => 0, 'linked' => 0, 'found' => 0];
                    do {
                        $page = $this->missing->linkedChildren($job, $child, $name, $parent->entityId, $at['after']);
                        $keys = array_column($page['items'], 'key');
                        $imported = $this->records->childKeys($jobId, $name, 0, $c['readEnd'], $keys);
                        $at['linked'] += count($page['items']);
                        $at['found'] += count(array_diff($keys, $imported));
                        $at['after'] = $page['last'];
                        if ($page['more'] && $budget->exhausted()) {
                            // Many children under one parent: the next step counts on from here.
                            $c['at'] = $at;
                            return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => false];
                        }
                    } while ($page['more']);
                    // A parent's tallies reach the step with the next seq, so a stopped step counts it once.
                    $c['linked'] += $at['linked'];
                    $c['found'] += $at['found'];
                }
                $c['at'] = null;
                $c['nextSeq'] = $parent->seq + 1;
                if ($budget->exhausted()) {
                    return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => false];
                }
            }
            if (count($parents) < self::PARENTS) {
                break;
            }
            if (! $save($c, $counters, $warnings)) {
                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => true];
            }
        }
        $map = $t->children()[$name] ?? [];
        $maxPercent = is_int($map['maxPercent'] ?? null) ? $map['maxPercent'] : self::MAX_PERCENT;
        if (0 === $c['found']) {
            $c = self::nextMap($c);
        } elseif ($c['found'] * 100 > $maxPercent * $c['linked']) {
            $p = intdiv($c['found'] * 100 + $c['linked'] - 1, max(1, $c['linked']));
            $what = sprintf(
                '%d of the %d %s of the records read are not in the feed (%d%%), more than the limit of %d%%',
                $c['found'],
                $c['linked'],
                $name,
                $p,
                $maxPercent,
            );
            $dry = true === ($job['dryRun'] ?? false);
            $warn($dry ? $what . ', so a real run would leave them alone' : $what);
            $c['refused'][] = $name;
            if ($dry) {
                // A dry run still plans the rows, as the missing phase's does (EmDash, review Minor 4).
                $c['stage'] = 'act';
                $c['nextSeq'] = 0;
            } else {
                $c = self::nextMap($c);
            }
        } else {
            $c['stage'] = 'act';
            $c['nextSeq'] = 0;
        }

        return ['c' => $c, 'counters' => $counters, 'done' => true, 'stopped' => false];
    }

    /**
     * The act stage of a map (§13.4): each candidate child of a parent read that no child of the map had the key of
     * in the first pass, and that this step hasn't decided yet, decided as the missing phase decides a post, with the
     * map's action, one row each.
     *
     * @param  array<string, mixed>                                                  $job
     * @param  Step                                                                  $c
     * @param  array<string, int>                                                    $counters
     * @param  Closure(array<string, mixed>, array<string, int>, list<string>): bool $save
     * @param  Closure(string): void                                                 $warn
     * @param  list<string>                                                          $warnings
     * @return Result
     */
    private function act(
        array $job,
        Template $t,
        array $c,
        string $name,
        array $counters,
        ImportBudget $budget,
        Closure $save,
        Closure $warn,
        array &$warnings
    ): array {
        $jobId = (int) $job['id'];
        $child = $t->child($name);
        $action = self::removingMaps($t)[$name] ?? 'trash';
        while (true) {
            $parents = $this->records->parentsReading($jobId, $name, $c['nextSeq'], $c['readEnd'], self::PARENTS);
            foreach ($parents as $parent) {
                if ('keyless' === ($parent->children[$name] ?? null)) {
                    $warn(self::KEYLESS_WARNING);
                } elseif (null !== $parent->entityId) {
                    $after = 0;
                    do {
                        $page = $this->missing->linkedChildren($job, $child, $name, $parent->entityId, $after);
                        $keys = array_column($page['items'], 'key');
                        $imported = $this->records->childKeys($jobId, $name, 0, $c['readEnd'], $keys);
                        $decided = $this->records->childKeys($jobId, $name, $c['fromSeq'], PHP_INT_MAX, $keys);
                        foreach ($page['items'] as $candidate) {
                            $key = $candidate['key'];
                            if (in_array($key, $imported, true) || in_array($key, $decided, true)) {
                                continue;
                            }
                            $named = [
                                'map' => $name,
                                'parentKey' => (string) $parent->sourceKey,
                                'parentId' => $parent->entityId,
                                'action' => $action,
                                'cap' => true,
                            ];
                            $seq = $c['fromSeq'] + $c['rows'];
                            // Never more removals than the count stage measured (review Minor 3).
                            $tally = ['found' => $c['found'], 'removed' => $c['removed']] + Missing::start(0);
                            $row = $this->missing->decide($job, $child, $tally, $candidate, $seq, $named);
                            [$c, $counters] = self::tally($row, $c, $counters);
                            ++$c['rows'];
                            if (! $save($c, $counters, $warnings)) {
                                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => true];
                            }
                            if ($budget->exhausted()) {
                                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => false];
                            }
                        }
                        $after = $page['last'];
                    } while ($page['more']);
                }
                // Each parent is its own unit (review I3): the next seq saved, and the budget checked, after it.
                $c['nextSeq'] = $parent->seq + 1;
                if ($budget->exhausted()) {
                    return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => false];
                }
            }
            if (count($parents) < self::PARENTS) {
                break;
            }
            if (! $save($c, $counters, $warnings)) {
                return ['c' => $c, 'counters' => $counters, 'done' => false, 'stopped' => true];
            }
        }

        return ['c' => self::nextMap($c), 'counters' => $counters, 'done' => true, 'stopped' => false];
    }

    /**
     * The rows a stopped step saved from its next seq on (as `Missing::repair()`): each final one counted, each
     * `writing` one settled, and `rows` past the last.
     *
     * @param  array<string, mixed> $job
     * @param  Step                 $c
     * @param  array<string, int>   $counters
     * @return array{0: Step, 1: array<string, int>}
     */
    private function repair(array $job, Template $t, array $c, array $counters, bool $restart): array
    {
        $maps = self::removingMaps($t);
        foreach ($this->records->from((int) $job['id'], $c['fromSeq'] + $c['rows']) as $seq => $row) {
            $map = (string) $row->childMap;
            if (RecordRow::WRITING === $row->status && isset($maps[$map])) {
                $named = [
                    'map' => $map,
                    'parentKey' => (string) $row->parentKey,
                    'parentId' => (int) Owner::linkedParent((int) $row->entityId, $map),
                    'action' => $maps[$map],
                ];
                $start = Missing::start(0);
                $settled = $this->missing->settleWriting($job, $t->child($map), $start, $seq, $row, $restart, $named);
                if (null === $settled) {
                    break;
                }
                $row = $settled;
            }
            [$c, $counters] = self::tally($row, $c, $counters);
            $c['rows'] = max($c['rows'], $seq + 1 - $c['fromSeq']);
        }

        return [$c, $counters];
    }

    /**
     * Counts a decided row on the job's counters, and a removal on the step.
     *
     * @param  Step               $c
     * @param  array<string, int> $counters
     * @return array{0: Step, 1: array<string, int>}
     */
    private static function tally(RecordRow $row, array $c, array $counters): array
    {
        $counter = $row->counter();
        if (null !== $counter) {
            $counters[$counter] = ($counters[$counter] ?? 0) + 1;
        }
        if ('childrenRemoved' === $counter) {
            ++$c['removed'];
        }

        return [$c, $counters];
    }

    /**
     * @param  Step $c
     * @return Step
     */
    private static function nextMap(array $c): array
    {
        return ['map' => $c['map'] + 1, 'stage' => 'count', 'nextSeq' => 0, 'at' => null, 'linked' => 0, 'found' => 0,
            'removed' => 0] + $c;
    }
}
