<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\MinRecords;
use FluxImporter\Jobs\Rules;
use FluxImporter\Notifications\NotificationRepository;
use FluxImporter\Notifications\NotifySetting;
use FluxImporter\Schedules\CronSyntax;
use FluxImporter\Schedules\PauseWords;
use FluxImporter\Schedules\RunVerdict;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Schedules\TriggerEndpoint;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\Problem;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use Normalizer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/schedules` (spec C13; EmDash `plugin/schedules.ts:606-805`): list, create, read, update, delete,
 * and Run now. Every check runs before any write. A route write compares and moves the route `revision`; a launch in
 * flight keeps the template, the source and the row itself (`schedule_busy`).
 */
final class SchedulesEndpoint extends BaseEndpoint
{
    /** The answer to a `missing` that is no setting (EmDash's `scheduleMissing` schema). */
    private const MISSING_RULE = 'missing is false, "template" or { maxPercent } from 0 to 100';

    private const WRITE_ATTEMPTS = 5;

    /** The runs the run log shows (WordPress plan, Task 17: "a schedule's last 10 runs"). */
    public const RUNS_SHOWN = 10;

    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly TemplateRepository $templates,
        private readonly SourceRepository $sources,
        private readonly TemplateValidator $validator,
        private readonly Scheduler $scheduler,
        private readonly ?JobRepository $jobs = null,
        private readonly ?NotificationRepository $notifications = null
    ) {
    }

    public function register(): void
    {
        $id = 'schedules/(?P<id>[A-Za-z0-9-]+)';
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('schedules', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('schedules', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute($id, ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute($id, ['methods' => 'PATCH, PUT, POST', 'callback' => [$this, 'update']]);
        $this->registerRoute($id, ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
        $this->registerRoute($id . '/run', ['methods' => 'POST', 'callback' => [$this, 'run']]);
        $this->registerRoute($id . '/runs', ['methods' => 'GET', 'callback' => [$this, 'runs']]);
        // WordPress Task 29: the push trigger's token, made (or rotated) and revoked by an administrator.
        $token = $id . '/trigger-token';
        $this->registerRoute($token, ['methods' => 'POST', 'callback' => [$this, 'createTriggerToken']]);
        $this->registerRoute($token, ['methods' => 'DELETE', 'callback' => [$this, 'revokeTriggerToken']]);
    }

    public function list(): WP_REST_Response
    {
        $items = array_map([self::class, 'view'], $this->schedules->all());

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->schedules->find($this->routeParam($request, 'id'));

        return null === $row ? $this->notFound() : new WP_REST_Response(['schedule' => self::view($row)]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = self::body($request);
        $name = self::name($body['name'] ?? null);
        if (null === $name) {
            return $this->invalidName();
        }
        $flags = $this->flags($body);
        if ($flags instanceof WP_Error) {
            return $flags;
        }
        $missing = $body['missing'] ?? null;
        if (array_key_exists('missing', $body) && ! self::validMissing($missing)) {
            return $this->error('invalid_options', self::MISSING_RULE, 400);
        }
        // WordPress Task 26 (EmDash Task 30): each run fails `TOO_FEW_RECORDS` below it.
        if (array_key_exists('minRecords', $body) && null !== MinRecords::problem($body['minRecords'])) {
            return $this->error('invalid_options', MinRecords::RULE, 400);
        }
        // WordPress Task 27 (EmDash Task 31): who is emailed, and when a run's summary goes.
        $notifyProblem = array_key_exists('notify', $body) ? NotifySetting::problem($body['notify']) : null;
        if (null !== $notifyProblem) {
            return $this->error('invalid_options', $notifyProblem, 400);
        }
        if (null !== $this->schedules->findByName($name)) {
            return $this->taken($name);
        }
        if ($this->schedules->count() >= Scheduler::MAX_SCHEDULES) {
            return $this->error('schedule_limit', sprintf(
                'A site has at most %d schedules; delete one first',
                Scheduler::MAX_SCHEDULES,
            ), 409);
        }
        $template = $this->checkedTemplate($body['templateId'] ?? null, $body['templateRevision'] ?? null);
        if ($template instanceof WP_Error) {
            return $template;
        }
        $source = $this->checkedSource($body['sourceId'] ?? null);
        if ($source instanceof WP_Error) {
            return $source;
        }
        $cron = $this->checkedCron($body['cron'] ?? null);
        if ($cron instanceof WP_Error) {
            return $cron;
        }
        $refused = $this->checkMissing($template, $missing);
        if (null !== $refused) {
            return $refused;
        }
        $user = get_current_user_id();
        $enabled = $flags['enabled'] ?? true;
        $row = $this->schedules->create([
            'name'             => $name,
            'templateId'       => $template['id'],
            'templateRevision' => (int) $template['revision'],
            'sourceId'         => $source['id'],
            'sourcePin'        => Scheduler::sourcePin($source, $this->scheduler->providers()),
            'cron'             => $cron,
            'publish'          => $flags['publish'] ?? true,
            'missing'          => $missing,
            'minRecords'       => MinRecords::of($body['minRecords'] ?? null),
            'notify'           => NotifySetting::of($body['notify'] ?? null),
            'enabled'          => $enabled,
            'nextRunAt'        => $enabled ? $this->scheduler->nextRunAt($cron) : null,
            'armedBy'          => $user,
            'createdBy'        => $user,
        ]);

        return null === $row
            ? $this->taken($name)
            : new WP_REST_Response(['schedule' => self::view($row)], 201);
    }

    /**
     * `schedules/update` (EmDash `updateSchedule`): checked against the row at `revision`, written onto the newest
     * row so a tick's write in between is kept. Switching it on takes the template's current revision, the source's
     * current pin and the caller as its owner (spec C9, C10).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $this->routeParam($request, 'id');
        $body = self::body($request);
        $first = $this->schedules->find($id);
        if (null === $first) {
            return $this->notFound();
        }
        $revision = $body['revision'] ?? null;
        if (! is_int($revision)) {
            return $this->error('invalid_options', 'revision is the schedule\'s revision, a whole number', 400);
        }
        if ($revision !== $first['revision']) {
            return $this->changed($first);
        }
        $patch = [];
        if (array_key_exists('name', $body)) {
            $name = self::name($body['name']);
            if (null === $name) {
                return $this->invalidName();
            }
            $other = $this->schedules->findByName($name);
            if (null !== $other && $other['id'] !== $id) {
                return $this->taken($name);
            }
            $patch['name'] = $name;
        }
        $flags = $this->flags($body);
        if ($flags instanceof WP_Error) {
            return $flags;
        }
        $patch += $flags;
        $missingGiven = array_key_exists('missing', $body);
        if ($missingGiven && null !== $body['missing'] && ! self::validMissing($body['missing'])) {
            return $this->error('invalid_options', self::MISSING_RULE, 400);
        }
        $minGiven = array_key_exists('minRecords', $body);
        if ($minGiven && null !== $body['minRecords'] && null !== MinRecords::problem($body['minRecords'])) {
            return $this->error('invalid_options', MinRecords::RULE, 400);
        }
        $notifyGiven = array_key_exists('notify', $body);
        $notifyProblem = $notifyGiven && null !== $body['notify'] ? NotifySetting::problem($body['notify']) : null;
        if (null !== $notifyProblem) {
            return $this->error('invalid_options', $notifyProblem, 400);
        }
        // `null` removes it; what the schedule runs changes with it (an open job keeps the limit it was made with).
        $missing = $missingGiven ? $body['missing'] : $first['missing'];
        $missingChanged = $missing !== $first['missing'];
        $enabling = true === ($flags['enabled'] ?? null) && ! $first['enabled'];
        $enabled = $flags['enabled'] ?? $first['enabled'];
        $templateId = $body['templateId'] ?? $first['templateId'];
        $sourceId = $body['sourceId'] ?? $first['sourceId'];
        $templateMoving = $templateId !== $first['templateId']
            || (
                array_key_exists('templateRevision', $body)
                && $body['templateRevision'] !== $first['templateRevision']
            );
        $sourceMoving = $sourceId !== $first['sourceId'];
        $moving = $templateMoving || $sourceMoving || $missingChanged;
        if ($moving && self::inFlight($first)) {
            return $this->busy($first);
        }
        if ($templateMoving || $enabling || $missingGiven) {
            if ($templateId !== $first['templateId'] && ! array_key_exists('templateRevision', $body)) {
                return $this->error('invalid_options', 'A new templateId needs its templateRevision', 400);
            }
            // Switched on, it runs the template's current version (spec C9) unless the caller names one.
            $want = $body['templateRevision']
                ?? ($enabling ? $this->currentRevision($templateId) : $first['templateRevision']);
            $template = $this->checkedTemplate($templateId, $want);
            if ($template instanceof WP_Error) {
                return $template;
            }
            // EmDash `updateSchedule`: the setting is checked against the template it will run with.
            $runs = $template['id'] !== $first['templateId']
                || (int) $template['revision'] !== $first['templateRevision'];
            $refused = $runs || $missingGiven ? $this->checkMissing($template, $missing) : null;
            if (null !== $refused) {
                return $refused;
            }
            $patch += ['templateId' => $template['id'], 'templateRevision' => (int) $template['revision']];
        }
        if ($missingChanged) {
            $patch['missing'] = $missing;
        }
        if ($minGiven) {
            // Not a move (EmDash `updateSchedule`): an open job keeps the minimum it was created with; null removes it.
            $patch['minRecords'] = MinRecords::of($body['minRecords']);
        }
        if ($notifyGiven) {
            // Not a move either (EmDash `updateSchedule`): the scheduler reads it when a run ends; null removes it.
            $patch['notify'] = NotifySetting::of($body['notify']);
        }
        if ($sourceMoving || $enabling) {
            $source = $this->checkedSource($sourceId);
            if ($source instanceof WP_Error) {
                return $source;
            }
            $patch += [
                'sourceId'  => $source['id'],
                'sourcePin' => Scheduler::sourcePin($source, $this->scheduler->providers()),
            ];
        }
        $cron = $first['cron'];
        if (array_key_exists('cron', $body)) {
            $cron = $this->checkedCron($body['cron']);
            if ($cron instanceof WP_Error) {
                return $cron;
            }
            $patch['cron'] = $cron;
        }
        $user = get_current_user_id();
        if ($enabling) {
            $patch += ['pause' => null, 'launchFailures' => 0];
        }
        if ($enabled && ($enabling || $moving)) {
            $patch['armedBy'] = $user;
        }
        if (! $enabled) {
            $patch += ['nextRunAt' => null, 'due' => null];
        } elseif ($enabling || array_key_exists('cron', $patch)) {
            $patch['nextRunAt'] = $this->scheduler->nextRunAt((string) $cron);
        }
        $patch += [
            'revision'  => $revision + 1,
            'updatedAt' => Scheduler::iso(microtime(true)),
            'updatedBy' => $user,
        ];
        $row = $first;
        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            $written = $this->schedules->write($id, (int) $row['version'], $patch);
            if (null !== $written) {
                return new WP_REST_Response(['schedule' => self::view($written)]);
            }
            $row = $this->schedules->find($id);
            if (null === $row) {
                return $this->notFound();
            }
            if ($row['revision'] !== $revision) {
                return $this->changed($row);
            }
            if ($moving && self::inFlight($row)) {
                return $this->busy($row);
            }
        }

        return $this->error('conflict', 'The schedule kept changing; try again', 409);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $this->routeParam($request, 'id');
        $given = $request->get_param('revision');
        $revision = is_numeric($given) ? (int) $given : null;
        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            $row = $this->schedules->find($id);
            if (null === $row) {
                return $this->notFound();
            }
            if (null === $revision || $revision !== $row['revision']) {
                return $this->changed($row);
            }
            if (self::inFlight($row)) {
                return $this->busy($row);
            }
            if ($this->schedules->delete($id, (int) $row['version'])) {
                // Its alerts about launches go with it; its jobs keep theirs until retention deletes the jobs.
                $this->notifications?->deleteSchedule($id);
                return new WP_REST_Response(['deleted' => true]);
            }
        }

        return $this->error('conflict', 'The schedule kept changing; try again', 409);
    }

    /**
     * Run now (EmDash `runSchedule`): a due mark, `force` kept, and a tick at once. Never a fetch in the request.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function run(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $this->routeParam($request, 'id');
        $force = $request->get_param('force');
        if (null !== $force && ! is_bool($force)) {
            return $this->error('invalid_options', 'force is true or false', 400);
        }
        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            $row = $this->schedules->find($id);
            if (null === $row) {
                return $this->notFound();
            }
            if (! $row['enabled']) {
                $why = is_array($row['pause']) ? sprintf(' (paused: %s)', $row['pause']['reason'] ?? '') : '';
                return $this->error('schedule_disabled', sprintf(
                    'Schedule %s is paused%s; switch it on first',
                    $row['name'],
                    $why,
                ), 409);
            }
            if (self::inFlight($row)) {
                return $this->busy($row);
            }
            $due = is_array($row['due']) ? $row['due'] : [];
            $mark = ['at' => $due['at'] ?? Scheduler::iso(microtime(true))];
            if (true === $force || true === ($due['force'] ?? null)) {
                $mark['force'] = true;
            }
            $written = $this->schedules->write($id, (int) $row['version'], ['due' => $mark]);
            if (null !== $written) {
                wp_schedule_single_event(time(), Scheduler::HOOK, ['now']);
                return new WP_REST_Response(['schedule' => self::view($written)]);
            }
        }

        return $this->error('conflict', 'The schedule kept changing; try again', 409);
    }

    /**
     * `POST schedules/<id>/trigger-token` (WordPress Task 29; EmDash `createTriggerToken`): a new token for the
     * schedule's push trigger, replacing any other (a rotation), with the trigger's URL. The token is answered once;
     * only its SHA-256 is stored. Not a route edit: the revision stays, so an open edit dialog still saves.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function createTriggerToken(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $this->routeParam($request, 'id');
        $row = $this->schedules->find($id);
        if (null === $row) {
            return $this->notFound();
        }
        if (TriggerEndpoint::importsUsers($this->templates, (string) $row['templateId'])) {
            // WordPress.org review, round 2: a webhook never starts a user import.
            return $this->error(TriggerEndpoint::USERS_CODE, TriggerEndpoint::USERS_MESSAGE, 403);
        }
        $made = TriggerEndpoint::newToken();
        $written = $this->writeTriggerHash($id, $made['hash']);
        if ($written instanceof WP_Error) {
            return $written;
        }

        return new WP_REST_Response(['token' => $made['token'], 'url' => TriggerEndpoint::url($id)], 201);
    }

    /**
     * `DELETE schedules/<id>/trigger-token` (EmDash `revokeTriggerToken`): no trigger; every token answers 401.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function revokeTriggerToken(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $written = $this->writeTriggerHash($this->routeParam($request, 'id'), null);

        return $written instanceof WP_Error ? $written : new WP_REST_Response(['revoked' => true]);
    }

    /**
     * Sets the trigger's hash (null removes it) on the newest row, leaving the revision as it is.
     */
    private function writeTriggerHash(string $id, ?string $hash): ?WP_Error
    {
        for ($attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++) {
            $row = $this->schedules->find($id);
            if (null === $row) {
                return $this->notFound();
            }
            if (null !== $this->schedules->write($id, (int) $row['version'], ['triggerTokenHash' => $hash])) {
                return null;
            }
        }

        return $this->error('conflict', 'The schedule kept changing; try again', 409);
    }

    /**
     * `GET schedules/<id>/runs` (WordPress Task 27, the run log): the schedule's last `RUNS_SHOWN` runs, newest first,
     * each `{jobId, at, outcome, counters, notified?}` as EmDash's `RunEntry`, and `alerts`, its emails about launches
     * that made no job, newest first. `notified` says who was emailed about the run's latest ending, and whether it
     * went.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function runs(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = $this->routeParam($request, 'id');
        if (null === $this->schedules->find($id)) {
            return $this->notFound();
        }
        $runs = [];
        foreach (null === $this->jobs ? [] : $this->jobs->finishedOfSchedule($id, self::RUNS_SHOWN) as $job) {
            $at = (string) ($job['finishedAt'] ?? $job['updatedAt']);
            $counters = $job['counters'];
            $entry = [
                'jobId'    => (int) $job['id'],
                'at'       => $at,
                'outcome'  => RunVerdict::of($job)['outcome'] ?? (string) $job['status'],
                'counters' => [
                    'created'   => (int) ($counters['created'] ?? 0),
                    'updated'   => (int) ($counters['updated'] ?? 0),
                    'unchanged' => (int) ($counters['unchanged'] ?? 0),
                    'failed'    => (int) ($counters['failed'] ?? 0),
                    'conflict'  => (int) ($counters['conflict'] ?? 0),
                    'locked'    => (int) ($counters['locked'] ?? 0),
                    'removed'   => (int) ($counters['removed'] ?? 0),
                ],
            ];
            if (isset($job['stats']['rolledBackBy'])) {
                $entry['rolledBack'] = ['by' => (int) $job['stats']['rolledBackBy']];
            }
            $told = $this->notifications?->forJob((int) $job['id'], $at) ?? [];
            if ([] !== $told) {
                $entry['notified'] = array_map(
                    static fn (array $n): array => ['to' => $n['to'], 'ok' => $n['ok']],
                    $told,
                );
            }
            $runs[] = $entry;
        }

        return new WP_REST_Response([
            'runs'   => $runs,
            'alerts' => $this->notifications?->forSchedule($id) ?? [],
        ]);
    }

    /**
     * What the routes show: the row without the storage version and `lastImport`, with the pause in words. A push
     * trigger shows as `trigger` and its URL, never its token's hash (EmDash `viewOf`).
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function view(array $row): array
    {
        $trigger = is_string($row['triggerTokenHash'] ?? null);
        unset($row['version'], $row['lastImport'], $row['triggerTokenHash']);
        if ($trigger) {
            $row['trigger'] = true;
            $row['triggerUrl'] = TriggerEndpoint::url((string) $row['id']);
        }
        foreach (['missing', 'minRecords', 'notify', 'lastTriggerAt'] as $key) {
            if (null === ($row[$key] ?? null)) {
                // Shown only when set (EmDash `viewOf`).
                unset($row[$key]);
            }
        }
        if (is_array($row['pause'])) {
            $reason = (string) ($row['pause']['reason'] ?? '');
            $row['pause']['message'] = PauseWords::of($reason);
        }

        return $row;
    }

    /**
     * @param  array<string, mixed> $body
     * @return array{publish?: bool, enabled?: bool}|WP_Error
     */
    private function flags(array $body): array|WP_Error
    {
        $flags = [];
        foreach (['publish', 'enabled'] as $flag) {
            if (! array_key_exists($flag, $body)) {
                continue;
            }
            if (! is_bool($body[$flag])) {
                return $this->error('invalid_options', sprintf('%s is true or false', $flag), 400);
            }
            $flags[$flag] = $body[$flag];
        }

        return $flags;
    }

    /**
     * The template at `$revision`, valid and fitting this site (EmDash `checkedTemplate`).
     *
     * @return array<string, mixed>|WP_Error
     */
    private function checkedTemplate(mixed $id, mixed $revision): array|WP_Error
    {
        $row = is_string($id) ? $this->templates->find($id) : null;
        if (null === $row) {
            return $this->error('template_not_found', 'templateId names no saved template', 404);
        }
        if (! is_int($revision) || $revision !== $row['revision']) {
            return $this->error('template_changed', sprintf(
                'Template %s is at revision %d, not %s; read it again',
                $row['name'],
                $row['revision'],
                is_scalar($revision) ? (string) $revision : 'none',
            ), 409, ['revision' => $row['revision']]);
        }
        if (true === $row['needs_remap']) {
            return $this->error('template_needs_remap', JobRunner::needsRemapMessage((string) $row['name']), 409);
        }
        $problems = $this->validator->validate($row['template']);
        if ([] === $problems) {
            $plain = json_decode(JsonValue::encode($row['template']), true);
            $problems = $this->validator->checkSite(Template::fromValidated(is_array($plain) ? $plain : []));
        }
        $notes = $row['migration_notes'] ?? null;
        if ([] === $problems && is_array($notes) && true === ($notes['filterRewriteNeeded'] ?? false)) {
            $problems = [new Problem(
                'source.filter',
                'the importer\'s filter rules wait to be rewritten',
                'filter_rewrite_needed',
            )];
        }
        if ([] !== $problems) {
            return $this->error('template_problems', sprintf(
                'Template %s does not fit the site; fix it before scheduling it',
                $row['name'],
            ), 409, ['problems' => array_map(static fn (Problem $p): string => (string) $p, $problems)]);
        }

        return $row;
    }

    /**
     * The schedule's `missing` against the template (EmDash `checkMissing`, Ruling 37): required with
     * `rules.missing`, refused without it, never above its threshold.
     *
     * @param array<string, mixed> $template The template's row.
     */
    private function checkMissing(array $template, mixed $missing): ?WP_Error
    {
        $plain = json_decode(JsonValue::encode($template['template']), true);
        $rule = is_array($plain) ? ($plain['rules']['missing'] ?? null) : null;
        if (! is_array($rule)) {
            return null === $missing
                ? null
                : $this->error('invalid_options', 'The template has no rules.missing; leave missing out', 400);
        }
        if (null === $missing) {
            return $this->error('missing_required', 'The template removes missing entries (rules.missing); '
                . 'set missing to false, "template" or { maxPercent }', 400);
        }
        $max = is_int($rule['maxPercent'] ?? null) ? $rule['maxPercent'] : Rules::MAX_PERCENT_DEFAULT;
        if (is_array($missing) && $missing['maxPercent'] > $max) {
            return $this->error('invalid_options', sprintf(
                'missing.maxPercent %d is over the template\'s %d; a schedule can lower the threshold, never raise it',
                $missing['maxPercent'],
                $max,
            ), 400);
        }

        return null;
    }

    /**
     * Whether `$value` is a `missing` setting: false, "template" or `{maxPercent}` from 0 to 100, nothing else.
     */
    private static function validMissing(mixed $value): bool
    {
        if (false === $value || 'template' === $value) {
            return true;
        }

        return is_array($value) && ['maxPercent'] === array_keys($value) && is_int($value['maxPercent'])
            && $value['maxPercent'] >= 0 && $value['maxPercent'] <= 100;
    }

    private function currentRevision(mixed $templateId): ?int
    {
        $row = is_string($templateId) ? $this->templates->find($templateId) : null;

        return null === $row ? null : (int) $row['revision'];
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    private function checkedSource(mixed $id): array|WP_Error
    {
        $row = is_string($id) ? $this->sources->find($id) : null;

        return null === $row ? $this->error('source_not_found', 'sourceId names no saved source', 404) : $row;
    }

    private function checkedCron(mixed $cron): string|WP_Error
    {
        $problem = is_string($cron) ? CronSyntax::problem($cron) : 'The schedule is empty';
        if (null !== $problem) {
            return $this->error('invalid_cron', $problem . '. ' . CronSyntax::CRON_RULE, 400);
        }

        return (string) $cron;
    }

    private static function name(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }
        if (class_exists(Normalizer::class)) {
            $name = (string) Normalizer::normalize($name, Normalizer::FORM_C);
        }
        $length = mb_strlen($name);

        return $length >= 1 && $length <= ScheduleRepository::NAME_MAX && trim($name) === $name ? $name : null;
    }

    /**
     * Whether a launch is in flight. One whose request died is taken up again by the next tick, never left.
     *
     * @param array<string, mixed> $row
     */
    private static function inFlight(array $row): bool
    {
        return is_array($row['current']);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>> $request
     * @return array<string, mixed>
     */
    private static function body(WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        if (! is_array($body) || ([] !== $body && array_is_list($body))) {
            $body = $request->get_body_params();
        }

        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function busy(array $row): WP_Error
    {
        $jobId = $row['current']['jobId'] ?? null;

        return $this->error('schedule_busy', sprintf(
            'Schedule %s is running a launch%s; wait for it to finish',
            $row['name'],
            null === $jobId ? '' : sprintf(' (job %d)', $jobId),
        ), 409, null === $jobId ? [] : ['jobId' => $jobId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function changed(array $row): WP_Error
    {
        return $this->error('schedule_changed', sprintf(
            'Schedule %s changed elsewhere (it is at revision %d); read it again',
            $row['name'],
            $row['revision'],
        ), 409, ['revision' => $row['revision']]);
    }

    private function invalidName(): WP_Error
    {
        return $this->error('invalid_name', 'A schedule name is 1-100 characters, without spaces around it', 400);
    }

    private function notFound(): WP_Error
    {
        return $this->error('schedule_not_found', 'Schedule not found', 404);
    }

    private function taken(string $name): WP_Error
    {
        return $this->error('name_taken', sprintf('A schedule named "%s" already exists', $name), 409);
    }
}
