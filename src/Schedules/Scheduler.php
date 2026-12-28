<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use Closure;
use FluxImporter\Importer\JobException;
use FluxImporter\Importer\StepBudget;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Retention;
use FluxImporter\Notifications\Notifier;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderForm;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use Throwable;

/**
 * The tick (spec C5-C12, C16; EmDash `pump.ts` and `launch.ts`): WP-Cron's `flux_importer_tick` every 5 minutes, and
 * the real-cron endpoint, run it.
 *
 * A tick deletes abandoned part files, marks the schedules whose time has passed as due, then does at most one
 * `StepBudget` of work, one unit at a time under the schedule's lock: a launch's start (busy, pins, owner, claim) and
 * first fetch step, a further fetch step, or one chunk of the launch's job. Each unit is given only the time left of
 * the tick, and none starts with less than `StepBudget::MIN_SECONDS` left. A launch in flight goes first, then the
 * oldest due mark. While work is left, a single tick follows 10 seconds later.
 */
final class Scheduler
{
    public const HOOK = 'flux_importer_tick';

    /** The recurring event's schedule, added to `cron_schedules`. */
    public const INTERVAL = 'flux_importer_five_minutes';

    public const INTERVAL_SECONDS = 300;

    /** When work is left, the next tick comes this much later. */
    public const CONTINUE_SECONDS = 10;

    /** Retention isn't run with less of the tick left than this. */
    private const MIN_PRUNE_SECONDS = 1.0;

    /** Failed launches in a row before the schedule pauses `fetch_failed` (EmDash `LAUNCH_FAILURES_TO_PAUSE`). */
    public const LAUNCH_FAILURES_TO_PAUSE = 3;

    public const MAX_SCHEDULES = 20;

    /** Part files older than this, named by no fetch, are abandoned (spec C16). */
    public const PART_MAX_AGE = 600;

    private const LOCK_PREFIX = 'flux_importer_schedule_lock_';

    /** The launch error codes that pause a schedule at once, and why (EmDash `PAUSES`, `launch.ts:57-66`). */
    private const PAUSES = [
        'SOURCE_NOT_FOUND'      => 'source_gone',
        'NOT_FOUND'             => 'source_gone',
        'CREDENTIAL_MISSING'    => 'credential_missing',
        'URL_BLOCKED'           => 'url_blocked',
        'TOO_LARGE'             => 'too_large',
        // WordPress Task 28 (EmDash Task 32, Ruling 34): a feed with more pages than the template's maxPages, or one
        // that pages to another host, stays that way until someone changes the template or the feed.
        'TOO_MANY_PAGES'        => 'too_many_pages',
        'PAGING_OTHER_HOST'     => 'paging_other_host',
        'INVALID_SOURCE'        => 'invalid_template',
        'INVALID_TEMPLATE'      => 'invalid_template',
        'TEMPLATE_NOT_RUNNABLE' => 'invalid_template',
        'FILTER_REWRITE_NEEDED' => 'invalid_template',
        // WordPress only (parity slice 5, T6): a template still waiting to be re-mapped.
        'TEMPLATE_NEEDS_REMAP'  => 'invalid_template',
        'UNSUPPORTED_FORMAT'    => 'invalid_template',
        'INVALID_OPTIONS'       => 'invalid_template',
        'TEMPLATE_NOT_FOUND'    => 'template_gone',
    ];

    private const CODE = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    /**
     * A run a webhook queued whose template now imports users is refused when it would start (WordPress.org review,
     * round 2): the schedule moved to a user template after its trigger marked it due. WordPress only.
     */
    public const TRIGGER_USERS_CODE = 'TRIGGER_USERS_REFUSED';

    /**
     * Fired when a launch ends (`connectors.md` §11.6, the end-of-run re-mark), with the schedule's source ID, its ID
     * and the outcome: `completed`, `failed` or `cancelled` (its job's end), `unchanged` (the feed hadn't changed, so
     * no job), `busy` (another import of the template held it) or `failed` (the launch failed before its job).
     */
    public const RUN_FINISHED = 'flux_importer_run_finished';

    /**
     * The config keys push owns for a source, which its schedule pin leaves out (`connectors.md` §11.6): filtered from
     * `[]` with the source's kind and config, so an add-on that owns push (Flux Importer Pro) names its toggle field
     * first, then any push-only secret and the secret field its receiver names (Shopify's `webhookSecret` with an
     * access token).
     * Each is left out as a config key and as a name in the config's `credentials` map. Turning push on or off, or
     * setting or rotating a push-only secret, then pauses no schedule. The toggle must be a `boolean` field of the
     * kind's form and every other name an optional `secret` or `secret-textarea` field; any other name still pins,
     * with a `_doing_it_wrong` notice.
     */
    public const PUSH_KEYS_FILTER = 'flux_importer/push_keys';

    /** A webhook's mark within this many seconds of the last is deferred to then (`TriggerEndpoint::INTERVAL_SECONDS`). */
    private const MARK_INTERVAL_SECONDS = 60;

    /** @var Closure(): float */
    private readonly Closure $now;

    /** @var Closure(): float */
    private readonly Closure $budget;

    /** @var Closure(string): void */
    private readonly Closure $log;

    /**
     * @param ScheduleRepository         $schedules The schedules.
     * @param TemplateRepository         $templates The saved templates.
     * @param SourceRepository           $sources   The saved sources.
     * @param FetchRunner                $fetches   Fetch steps.
     * @param StagedFiles                $staged    The staged and part files.
     * @param ScheduleJobs               $jobs      The launches' jobs (`RunnerJobs`).
     * @param LockInterface              $lock      One lock per schedule.
     * @param Closure(): float|null      $now    The clock, in seconds.
     * @param Closure(): float|null      $budget A tick's budget; `StepBudget::seconds()` by default.
     * @param Closure(string): void|null $log    Where a launch error's message goes; PHP's error log by default.
     * @param Notifier|null              $notifier Run notifications (WordPress Task 27); none without it.
     */
    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly TemplateRepository $templates,
        private readonly SourceRepository $sources,
        private readonly FetchRunner $fetches,
        private readonly StagedFiles $staged,
        private readonly ScheduleJobs $jobs,
        private readonly LockInterface $lock,
        ?Closure $now = null,
        ?Closure $budget = null,
        ?Closure $log = null,
        private readonly ?Notifier $notifier = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->budget = $budget ?? static fn (): float => StepBudget::seconds();
        $this->log = $log ?? static function (string $line): void {
            error_log($line); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        };
    }

    /**
     * The site's source providers, for `sourcePin()`.
     */
    public function providers(): ProviderRegistry
    {
        return $this->fetches->providers();
    }

    /**
     * The option row that locks schedule `$id`.
     */
    public static function lockName(string $id): string
    {
        return self::LOCK_PREFIX . $id;
    }

    /**
     * A source's pin (EmDash `sourcePinOf`): the SHA-256 of its URL and credential name, or of a provider's kind and
     * config without the keys a fetch pinned (`pinnedKeys`, such as an SFTP host key), so a fetch's pin never pauses
     * a schedule, and without the keys push owns (`PUSH_KEYS_FILTER`, bounded by the kind's form in `$providers`), so
     * push's toggle and secret never do either. Without `$providers`, every config key pins. A config holding none of
     * the push keys has the pin it always had. A change to either pauses the schedule at its next launch.
     *
     * @param array<string, mixed>  $source    A source row.
     * @param ProviderRegistry|null $providers The site's providers, whose forms bound the push keys.
     */
    public static function sourcePin(array $source, ?ProviderRegistry $providers = null): string
    {
        $kind = (string) ($source['kind'] ?? UrlProvider::KIND);
        $config = $source['config'] ?? null;
        $keys = $source['pinnedKeys'] ?? [];
        if (is_array($config) && is_array($keys) && [] !== $keys) {
            $config = array_diff_key($config, array_flip(array_filter($keys, 'is_string')));
        }
        if (UrlProvider::KIND !== $kind && is_array($config) && null !== $providers) {
            $config = self::withoutPushKeys($kind, $config, $providers->form($kind));
        }
        $pinned = UrlProvider::KIND === $kind
            ? ['url' => $source['url'] ?? null, 'credential' => $source['credential'] ?? null]
            : ['kind' => $kind, 'config' => $config];

        return hash('sha256', (string) wp_json_encode($pinned));
    }

    /**
     * The next run of `$cron` after `$after` (now by default), ISO 8601; null for an expression that is refused.
     */
    public function nextRunAt(string $cron, ?float $after = null): ?string
    {
        $next = CronSyntax::next($cron, $after ?? $this->clock());

        return null === $next ? null : self::iso((float) $next);
    }

    /**
     * `$config` without the keys push owns (`PUSH_KEYS_FILTER`), as config keys and as names in its `credentials` map;
     * a map that leaves empty goes too (EmDash `withoutKeys`). Only the names `pushKeyOf()` allows for the kind's
     * form are left out.
     *
     * @param  string                    $kind   The source's kind.
     * @param  array<array-key, mixed>   $config The source's config.
     * @param  array<string, mixed>|null $form   The kind's checked form.
     * @return array<array-key, mixed>
     */
    private static function withoutPushKeys(string $kind, array $config, ?array $form): array
    {
        /** @var mixed $named */
        $named = apply_filters(self::PUSH_KEYS_FILTER, [], $kind, $config);
        $keys = [];
        // The first name is the toggle; the others are push's secrets.
        foreach (is_array($named) ? array_values($named) : [] as $i => $name) {
            if (is_string($name) && self::pushKeyOf($kind, $name, 0 === $i, $form)) {
                $keys[$name] = true;
            }
        }
        if ([] === $keys) {
            return $config;
        }
        $config = array_diff_key($config, $keys);
        if (is_array($config['credentials'] ?? null)) {
            $kept = array_diff_key($config['credentials'], $keys);
            if (count($kept) < count($config['credentials'])) {
                if ([] === $kept) {
                    unset($config['credentials']);
                } else {
                    $config['credentials'] = $kept;
                }
            }
        }

        return $config;
    }

    /**
     * Whether the pin may leave `$name` out for push (`connectors.md` §11.6): the toggle (`$toggle`, the filter's
     * first name) must be a `boolean` field of the kind's form, and any other name an optional `secret` or
     * `secret-textarea` field (never `credentials`). A text or choice field (`store`, `shop`, `resource`, `status`,
     * `auth`) says what is fetched, so it always pins. Any other name still pins, with a `_doing_it_wrong` notice.
     *
     * @param string                    $kind   The source's kind.
     * @param string                    $name   A name the filter answered.
     * @param bool                      $toggle Whether it is the first name, the toggle.
     * @param array<string, mixed>|null $form   The kind's checked form.
     */
    private static function pushKeyOf(string $kind, string $name, bool $toggle, ?array $form): bool
    {
        foreach ((array) ($form['fields'] ?? []) as $field) {
            if (is_array($field) && ($field['name'] ?? null) === $name) {
                $type = $field['type'] ?? null;
                $allowed = $toggle
                    ? 'boolean' === $type
                    : true !== ($field['required'] ?? false) && 'credentials' !== $name
                        && in_array($type, ProviderForm::SECRET_TYPES, true);
                if ($allowed) {
                    return true;
                }
                break;
            }
        }
        $message = $toggle
            ? sprintf(
                'The push toggle "%s" of the kind "%s" still pins: it isn\'t a boolean field of the kind\'s form',
                $name,
                $kind,
            )
            : sprintf(
                'The push key "%s" of the kind "%s" still pins: it isn\'t an optional secret or secret-textarea field '
                    . 'of the kind\'s form',
                $name,
                $kind,
            );
        _doing_it_wrong(esc_html(self::PUSH_KEYS_FILTER), esc_html($message), '1.0.0');

        return false;
    }

    /**
     * Marks the source's schedules due at the earliest moment the trigger's rules allow (`connectors.md` §11.3 step
     * 9 and §11.7 "Marks"), for an add-on that hears a source changed (Flux Importer Pro's push). Each schedule of the
     * source, in turn:
     *
     * - a paused one is left alone, and so is one whose template imports users (a webhook never starts a user
     *   import; WordPress only);
     * - a busy one (its launch in flight) is left alone: its run's end is the moment to mark it again, through
     *   `RUN_FINISHED`;
     * - one whose last trigger was less than 60 s ago is deferred, not refused: it is due at that trigger plus 60 s
     *   (`due.notBefore`), never more than 60 s from now, which also counts as its last trigger, and a tick is
     *   scheduled for then;
     * - any other is marked due now, as the trigger marks it (`webhookMark()`), with a tick at once.
     *
     * A schedule already due stays due, never later than it was. The mark is only a mark, as the trigger's is: the tick
     * starts the run under the schedule's lock, and every write compares the row's version. Answers how many schedules
     * are marked or deferred.
     */
    public function markDueSoon(string $sourceId): int
    {
        $count = 0;
        $wake = null;
        foreach ($this->schedules->usingSource($sourceId) as $row) {
            for ($attempt = 0; $attempt < 5 && null !== $row; $attempt++) {
                if (
                    ! $row['enabled'] || null !== $row['current']
                    || TriggerEndpoint::importsUsers($this->templates, (string) $row['templateId'])
                ) {
                    break;
                }
                $now = $this->clock();
                $last = is_string($row['lastTriggerAt']) ? strtotime($row['lastTriggerAt']) : false;
                $due = is_array($row['due']) ? $row['due'] : null;
                // Never more than the interval away: a last trigger in the future (the clock moved back) defers no
                // further than the trigger's own refusal does.
                $from = false === $last ? $now : min(
                    max($now, (float) ($last + self::MARK_INTERVAL_SECONDS)),
                    $now + self::MARK_INTERVAL_SECONDS,
                );
                $held = is_string($due['notBefore'] ?? null) ? (float) strtotime($due['notBefore']) : null;
                if (null !== $due && (null === $held || $held <= $from)) {
                    // Already due then or sooner.
                    ++$count;
                    $wake = min($wake ?? PHP_FLOAT_MAX, $held ?? $now);
                    break;
                }
                $mark = self::webhookMark($due, self::iso($now));
                if ($from > $now) {
                    $mark['notBefore'] = self::iso($from);
                }
                $written = $this->schedules->write((string) $row['id'], (int) $row['version'], [
                    'due'           => $mark,
                    'lastTriggerAt' => self::iso($from),
                ]);
                if (null !== $written) {
                    ++$count;
                    $wake = min($wake ?? PHP_FLOAT_MAX, $from);
                    break;
                }
                // A tick, a route or another mark changed the row: decide again on the newest.
                $row = $this->schedules->find((string) $row['id']);
            }
        }
        if (null !== $wake) {
            if ($wake > $this->clock()) {
                $at = (int) ceil($wake);
                // Its time in the arguments: WP-Cron drops an event like one already due within 10 minutes.
                wp_schedule_single_event($at, self::HOOK, ['soon', $at]);
            } else {
                self::tickNow();
            }
        }

        return $count;
    }

    /**
     * The due mark a webhook sets (the trigger, and `markDueSoon()`): the time of a mark already there, else `$at`;
     * `force` kept; and `by: "trigger"` unless Run now or the clock set the mark first, so the tick refuses the run if
     * the schedule now imports users. A deferral (`notBefore`) isn't kept: the trigger's mark is due now.
     *
     * @param  array<string, mixed>|null $due The schedule's due mark, if any.
     * @return array<string, mixed>
     */
    public static function webhookMark(?array $due, string $at): array
    {
        $due ??= [];
        $mark = ['at' => is_string($due['at'] ?? null) ? $due['at'] : $at];
        if (true === ($due['force'] ?? null)) {
            $mark['force'] = true;
        }
        // Only a mark a webhook made says so: one Run now or the clock set first stays theirs.
        if ([] === $due || TriggerEndpoint::BY === ($due['by'] ?? null)) {
            $mark['by'] = TriggerEndpoint::BY;
        }

        return $mark;
    }

    /**
     * As Run now: a tick at once. WP-Cron is woken too, so a site without visitors runs it; a site on real cron
     * (`DISABLE_WP_CRON`) runs it at its next cron call.
     */
    public static function tickNow(): void
    {
        wp_schedule_single_event(time(), self::HOOK, ['now']);
        if (! defined('DISABLE_WP_CRON') || ! DISABLE_WP_CRON) {
            spawn_cron();
        }
    }

    /**
     * Whether the schedule's due mark is deferred past `$now` (`markDueSoon()`).
     *
     * @param array<string, mixed> $row
     */
    private static function waiting(array $row, float $now): bool
    {
        $at = $row['due']['notBefore'] ?? null;

        return is_string($at) && (float) strtotime($at) > $now;
    }

    public function tick(): void
    {
        $start = $this->clock();
        $budget = (float) ($this->budget)();
        $deadline = $start + $budget;
        $this->sweep($start);
        $this->markDue($start);
        $shares = $this->shares();
        $reserve = $shares[0] + $shares[1];
        $rollbacks = false;
        $first = $reserve > 0.0 && $budget - $reserve < StepBudget::MIN_SECONDS;
        if ($first) {
            // Too short a tick to share: the waiting rollback and retention go first, and the first unit still runs.
            $rollbacks = $this->background($deadline, 0, $shares);
            $reserve = 0.0;
        }
        $skip = [];
        $units = 0;
        while (true) {
            // The share kept for a waiting rollback and for retention isn't the units' to spend.
            $left = $deadline - $reserve - $this->clock();
            if ($units > 0 && $left < StepBudget::MIN_SECONDS) {
                // Too little for another unit: it would run past the tick's budget (spec C6). The first always runs,
                // so a host whose budget is the 5 s minimum still makes progress.
                break;
            }
            $row = $this->nextUnit($skip);
            if (null === $row) {
                break;
            }
            $id = (string) $row['id'];
            $token = $this->lock->acquire(self::lockName($id));
            if (null === $token) {
                // Another tick works on it.
                $skip[$id] = true;
                continue;
            }
            ++$units;
            self::allowTime($left);
            try {
                $again = $this->advance($id, $left);
            } catch (Throwable $e) {
                // One schedule's unexpected error must not hold the others up (EmDash `launch()`).
                $this->crashed($id, $e);
                $again = false;
            } finally {
                $this->lock->release(self::lockName($id), $token);
            }
            if (! $again) {
                $skip[$id] = true;
            }
        }
        if (! $first) {
            $rollbacks = $this->background($deadline, $units, $shares);
        }
        if ($rollbacks || $this->workLeft()) {
            wp_schedule_single_event((int) $this->clock() + self::CONTINUE_SECONDS, self::HOOK, ['continue']);
        }
    }

    /**
     * The seconds a tick keeps from its units for its background work, so schedules in flight starve neither:
     * `StepBudget::MIN_SECONDS` for an unfinished rollback, and `Retention::SECONDS` for due retention.
     *
     * @return array{0: float, 1: float} The rollbacks' share, then retention's.
     */
    private function shares(): array
    {
        try {
            $waiting = $this->jobs->waiting();
        } catch (Throwable $e) {
            ($this->log)('Flux Importer: checking background work: ' . $e->getMessage());

            return [0.0, 0.0];
        }

        return [
            $waiting['rollbacks'] ? StepBudget::MIN_SECONDS : 0.0,
            $waiting['retention'] ? Retention::SECONDS : 0.0,
        ];
    }

    /**
     * The tick's work after its due schedules, with the time they left: unfinished rollbacks stepped on (WordPress
     * Ruling 31), then retention, at most `Retention::SECONDS` of it (parity slice 7, spec R13). Each that has a share
     * kept (`shares()`) takes at least that share, even when the units ran over theirs, and the rollbacks leave
     * retention its share. True when a rollback has more to do.
     *
     * @param float                     $deadline The tick's end.
     * @param int                       $units    The units the tick ran.
     * @param array{0: float, 1: float} $shares   `shares()`.
     */
    private function background(float $deadline, int $units, array $shares): bool
    {
        [$rollbackShare, $retentionShare] = $shares;
        $more = false;
        $left = $deadline - $this->clock();
        if (0 === $units || $rollbackShare > 0.0 || $left >= StepBudget::MIN_SECONDS) {
            $seconds = max($left - $retentionShare, $rollbackShare, 0.0);
            self::allowTime($seconds);
            try {
                $more = $this->jobs->stepRollbacks($seconds);
            } catch (Throwable $e) {
                ($this->log)('Flux Importer: stepping rollbacks: ' . $e->getMessage());
            }
        }
        $left = $deadline - $this->clock();
        if ($retentionShare > 0.0 || $left >= self::MIN_PRUNE_SECONDS) {
            try {
                // Jobs past retention go with their rows and journals.
                $this->jobs->prune(min(max($left, $retentionShare), Retention::SECONDS));
            } catch (Throwable $e) {
                ($this->log)('Flux Importer: pruning jobs: ' . $e->getMessage());
            }
        }

        return $more;
    }

    /**
     * Gives the request time for a unit of `$seconds` and the work after it, where PHP has a limit and lets it be
     * raised; `set_time_limit()` restarts PHP's count from now.
     */
    private static function allowTime(float $seconds): void
    {
        $limit = self::timeLimitFor((int) ini_get('max_execution_time'), $seconds);
        if (null !== $limit && function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host may disable it.
            @set_time_limit($limit);
        }
    }

    /**
     * The limit to set before a unit of `$seconds` where PHP's is `$current` (0: none, so null): the unit and
     * `StepBudget::RESERVE_SECONDS`, but never below `$current`. `set_time_limit()` restarts PHP's count, so
     * this only ever adds time, for the tick and for whatever runs after it in the same request.
     */
    public static function timeLimitFor(int $current, float $seconds): ?int
    {
        if ($current <= 0) {
            return null;
        }

        return max($current, (int) ceil($seconds) + StepBudget::RESERVE_SECONDS);
    }

    /**
     * A unit threw what nothing expected: a failed launch, `INTERNAL_ERROR`, which counts toward the pause.
     */
    private function crashed(string $id, Throwable $e): void
    {
        try {
            $row = $this->schedules->find($id);
            if (null === $row) {
                return;
            }
            $this->logFailure($row, 'INTERNAL_ERROR', $e->getMessage());
            $jobId = $this->launchJob($row);
            if (null === $jobId) {
                $this->failed($row, 'INTERNAL_ERROR', null);
                return;
            }
            // The launch has a job: ending it would leave the job to nobody. The failure is recorded and the launch
            // keeps the job, which the next tick drives to its end.
            $this->keepJob($row, $jobId);
        } catch (Throwable $again) {
            ($this->log)(sprintf('Flux Importer: schedule %s: %s', $id, $again->getMessage()));
        }
    }

    /**
     * The job the schedule's launch created: the one on its row, or the template's unfinished job made under this
     * launch's marker. Null when it has none.
     *
     * @param array<string, mixed> $row
     */
    private function launchJob(array $row): ?int
    {
        if (null === $row['current']) {
            return null;
        }
        if (isset($row['current']['jobId'])) {
            return (int) $row['current']['jobId'];
        }
        $marker = self::launchMarker($row);
        $active = null === $marker ? null : $this->jobs->active((string) $row['templateId']);

        return null !== $active && $marker === ($active['launch'] ?? null) ? (int) $active['id'] : null;
    }

    /**
     * Records a crashed unit as a failed launch while the launch keeps its job (spec C6).
     *
     * @param array<string, mixed> $row
     */
    private function keepJob(array $row, int $jobId): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $now = $this->clock();
            $failures = (int) $row['launchFailures'] + 1;
            $patch = [
                'current'        => ['phase' => 'job', 'jobId' => $jobId] + (array) $row['current'],
                'lastLaunch'     => [
                    'at'        => self::iso($now),
                    'outcome'   => 'failed',
                    'errorCode' => 'INTERNAL_ERROR',
                    'jobId'     => $jobId,
                ],
                'launchFailures' => $failures,
            ];
            if ($failures >= self::LAUNCH_FAILURES_TO_PAUSE) {
                $patch += self::pausing($row, 'fetch_failed', $now, $jobId);
            }
            if (null !== $this->schedules->write((string) $row['id'], (int) $row['version'], $patch)) {
                $paused = isset($patch['pause']) && $row['enabled'] ? 'fetch_failed' : null;
                $this->notifier?->launchFailed(
                    (string) $row['id'],
                    'INTERNAL_ERROR',
                    self::streakFailure($row),
                    $paused,
                );
                return;
            }
            $row = $this->schedules->find((string) $row['id']);
            if (null === $row) {
                return;
            }
        }
    }

    /**
     * The marker a launch's job carries (`<schedule id>:<claim token>`), so the launch adopts its own job and no
     * other; null for a claim made before markers.
     *
     * @param array<string, mixed> $row
     */
    private static function launchMarker(array $row): ?string
    {
        $token = $row['current']['launch'] ?? null;

        return is_string($token) && '' !== $token ? $row['id'] . ':' . $token : null;
    }

    /**
     * Whether a launch is in flight or a schedule is due. A mark deferred past now isn't work yet: its own tick comes
     * at its time (`markDueSoon()`).
     */
    public function workLeft(): bool
    {
        $now = $this->clock();
        foreach ($this->schedules->all() as $row) {
            if (null !== $row['current'] || ($row['enabled'] && null !== $row['due'] && ! self::waiting($row, $now))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes part files no fetch has touched for `PART_MAX_AGE` and none names (spec C16), and file fields' uploads
     * no source names a day after they were staged.
     */
    private function sweep(float $now): void
    {
        $named = [];
        foreach ($this->sources->all() as $source) {
            if (is_string($source['fetchState']['part'] ?? null)) {
                $named[] = $source['fetchState']['part'];
            }
        }
        $this->staged->sweepParts(self::PART_MAX_AGE, $named, $now);
        // File fields' uploads no source named for 24 hours (connectors.md §2.8 "Retention").
        $this->fetches->files()->sweep();
        try {
            // Dry runs idle for an hour go too (parity slice 6, spec J12).
            $this->jobs->clearDryRuns();
        } catch (Throwable $e) {
            ($this->log)('Flux Importer: clearing dry runs: ' . $e->getMessage());
        }
    }

    /**
     * Marks every enabled schedule whose next run has passed as due, once however many runs it missed, and moves its
     * next run on. One whose launch is still in flight is skipped as `busy` (spec C5).
     */
    private function markDue(float $now): void
    {
        foreach ($this->schedules->all() as $row) {
            $next = $row['nextRunAt'];
            if (! $row['enabled'] || ! is_string($next) || (float) strtotime($next) > $now) {
                continue;
            }
            $patch = ['nextRunAt' => $this->nextRunAt((string) $row['cron'], $now)];
            if (null !== $row['current']) {
                $jobId = $row['current']['jobId'] ?? null;
                $patch['lastLaunch'] = ['at' => self::iso($now), 'outcome' => 'busy']
                    + (null === $jobId ? [] : ['jobId' => $jobId]);
            } elseif (null === $row['due']) {
                $patch['due'] = ['at' => $next];
            } elseif (TriggerEndpoint::BY === ($row['due']['by'] ?? null) || isset($row['due']['notBefore'])) {
                // Its own time has come too, so the run is a scheduled one, not only the webhook's, and a webhook's
                // deferral (`markDueSoon()`) no longer holds it back.
                $due = $row['due'];
                unset($due['by'], $due['notBefore']);
                $patch['due'] = $due;
            }
            // A lost write is another tick's: it marked the schedule.
            $this->schedules->write((string) $row['id'], (int) $row['version'], $patch);
        }
    }

    /**
     * The next schedule to work on: a launch in flight (oldest claim first), else the oldest due mark, leaving out a
     * mark deferred past now.
     *
     * @param  array<string, true> $skip
     * @return array<string, mixed>|null
     */
    private function nextUnit(array $skip): ?array
    {
        $flight = [];
        $due = [];
        $now = $this->clock();
        foreach ($this->schedules->all() as $row) {
            if (isset($skip[$row['id']])) {
                continue;
            }
            if (null !== $row['current']) {
                $flight[] = $row;
            } elseif ($row['enabled'] && null !== $row['due'] && ! self::waiting($row, $now)) {
                $due[] = $row;
            }
        }
        usort($flight, static fn (array $a, array $b): int => strcmp(
            (string) ($a['current']['claimedAt'] ?? ''),
            (string) ($b['current']['claimedAt'] ?? ''),
        ));
        usort($due, static fn (array $a, array $b): int => strcmp(
            (string) ($a['due']['at'] ?? ''),
            (string) ($b['due']['at'] ?? ''),
        ));

        return $flight[0] ?? $due[0] ?? null;
    }

    /**
     * One unit of the schedule's work, under its lock. True when the schedule may have more for this tick.
     */
    private function advance(string $id, float $seconds): bool
    {
        // Read again under the lock: another tick may have claimed, advanced or ended the launch.
        $row = $this->schedules->find($id);
        if (null === $row) {
            return false;
        }
        if (null === $row['current']) {
            if (! $row['enabled'] || null === $row['due'] || self::waiting($row, $this->clock())) {
                return false;
            }
            $row = $this->start($row);
            if (null === $row) {
                return false;
            }
        }
        $previous = get_current_user_id();
        wp_set_current_user((int) $row['armedBy']);
        try {
            return 'job' === ($row['current']['phase'] ?? null)
                ? $this->jobStep($row, $seconds)
                : $this->fetchStep($row, $seconds);
        } finally {
            wp_set_current_user($previous);
        }
    }

    /**
     * A launch's start (EmDash `launch.ts` steps 1-3), after one WordPress check: a run a webhook queued is refused
     * when its template now imports users. Then busy while another import of the template is unfinished; then
     * the pins and the owner, each a pause before any fetch; then the claim, which consumes the due mark. Null when
     * the launch ends here.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function start(array $row): ?array
    {
        if (
            TriggerEndpoint::BY === ($row['due']['by'] ?? null)
            && TriggerEndpoint::importsUsers($this->templates, (string) $row['templateId'])
        ) {
            // Not a failed fetch: no pause, no count toward one. The webhook's token is refused from now on anyway.
            ($this->log)(sprintf(
                'Flux Importer: schedule %s: a webhook queued this run, and its template now imports users, so it was'
                . ' not started',
                $row['id'],
            ));
            $this->end($row, ['lastLaunch' => [
                'at'        => self::iso($this->clock()),
                'outcome'   => 'failed',
                'errorCode' => self::TRIGGER_USERS_CODE,
            ]]);
            return null;
        }
        $busy = $this->jobs->active((string) $row['templateId']);
        if (null !== $busy) {
            // Before any fetch, so a feed error while the wizard imports never counts toward the pause.
            $this->end($row, ['lastLaunch' => [
                'at'      => self::iso($this->clock()),
                'outcome' => 'busy',
                'jobId'   => $busy['id'],
            ]]);
            return null;
        }
        $template = $this->templates->find((string) $row['templateId']);
        $source = $this->sources->find((string) $row['sourceId']);
        $owner = (int) $row['armedBy'];
        $refusal = match (true) {
            null === $template => ['TEMPLATE_NOT_FOUND', 'template_gone'],
            (int) $template['revision'] !== (int) $row['templateRevision'] => ['TEMPLATE_CHANGED', 'template_changed'],
            null === $source => ['SOURCE_NOT_FOUND', 'source_gone'],
            self::sourcePin($source, $this->providers()) !== $row['sourcePin'] => ['SOURCE_CHANGED', 'source_changed'],
            false === get_userdata($owner) || ! user_can($owner, 'manage_options') => ['CREATOR_GONE', 'creator_gone'],
            default => null,
        };
        if (null !== $refusal) {
            $this->failed($row, $refusal[0], $refusal[1]);
            return null;
        }
        $force = true === ($row['due']['force'] ?? null);

        return $this->schedules->write((string) $row['id'], (int) $row['version'], [
            'due'     => null,
            'current' => [
                'phase'     => 'fetch',
                'claimedAt' => self::iso($this->clock()),
                'launch'    => bin2hex(random_bytes(8)),
            ] + ($force ? ['force' => true] : []),
        ]);
    }

    /**
     * One fetch step, within `$seconds`; when the fetch is complete, the unchanged check and the job (spec C8, C12).
     *
     * @param array<string, mixed> $row
     */
    private function fetchStep(array $row, float $seconds): bool
    {
        $force = true === ($row['current']['force'] ?? null);
        // The template's paging (WordPress Task 28): a paged feed is fetched whole, every page in one file.
        $template = $this->templates->find((string) $row['templateId']);
        $paged = is_array($template['template'] ?? null) ? Paging::of($template['template']['source'] ?? null) : null;
        try {
            $outcome = $this->fetches->step(
                (string) $row['sourceId'],
                $force,
                min(FetchRunner::WEB_YIELD_SECONDS, $seconds),
                $paged,
            );
        } catch (ProviderError $e) {
            if ('FETCH_IN_PROGRESS' === $e->errorCode) {
                // Another request is in a step of this source's fetch; the next tick goes on.
                return false;
            }
            $code = 'NOT_FOUND' === $e->errorCode ? 'SOURCE_NOT_FOUND' : $e->errorCode;
            $this->logFailure($row, $code, $e->getMessage());
            $this->failed($row, $code, self::PAUSES[$code] ?? null);
            return false;
        }
        if (! $outcome->done) {
            // A step that waits on another request's OAuth refresh goes on at a later tick.
            return null === $outcome->retryAt;
        }
        $fetch = $outcome->fetch;
        $path = null === $fetch ? null : $this->staged->path($fetch->stagedId);
        if (null === $fetch || null === $path) {
            $this->logFailure($row, 'NOT_STAGED', 'The fetched file is not in the staged store');
            $this->failed($row, 'NOT_STAGED', null);
            return false;
        }
        $last = $row['lastImport'];
        if (
            ! $force && is_array($last) && $fetch->sha256 === ($last['sha256'] ?? null)
            && $row['templateId'] === ($last['templateId'] ?? null)
            && (int) $row['templateRevision'] === (int) ($last['templateRevision'] ?? 0)
        ) {
            $this->end($row, ['lastLaunch' => ['at' => self::iso($this->clock()), 'outcome' => 'unchanged']]);
            return false;
        }
        $options = ['publish' => (bool) $row['publish'], 'force' => $force, 'scheduleId' => (string) $row['id']];
        // Parity slice 8 (Ruling 37, EmDash `missingOption`): none set or "template" is the template's own.
        if (false === $row['missing']) {
            $options['missing'] = false;
        } elseif (is_array($row['missing'])) {
            $options['missing'] = ['maxPercent' => (int) ($row['missing']['maxPercent'] ?? 0)];
        } elseif (null === $row['missing']) {
            // Ruling 38: none chosen (a schedule saved before database version 13): a template that removes missing
            // entries skips its phase, with a warning, until someone chooses.
            $options['missingUnset'] = true;
        }
        // WordPress Task 26 (EmDash Task 30, `launch.ts`): the job fails `TOO_FEW_RECORDS` below the setting.
        if (is_int($row['minRecords'] ?? null)) {
            $options['minRecords'] = $row['minRecords'];
        }
        $marker = self::launchMarker($row);
        if (null !== $marker) {
            $options['launch'] = $marker;
        }
        try {
            $jobId = $this->jobs->create(
                (string) $row['templateId'],
                new JobSource(JobSource::SOURCE, (string) $row['sourceId']),
                $options,
            );
        } catch (JobException $e) {
            $code = strtoupper($e->errorCode);
            if ('JOB_IN_PROGRESS' !== $code) {
                $this->logFailure($row, $code, $e->getMessage());
                // A source the reader couldn't parse keeps the reader's code, for its alert (WordPress Task 27).
                $sourceCode = 'SOURCE_ERROR' === $code && is_string($e->data['code'] ?? null) ? $e->data['code'] : null;
                $this->failed($row, $code, self::PAUSES[$code] ?? null, $sourceCode);
                return false;
            }
            // A template runs one real job at a time. One carrying this launch's marker is its own, made by a
            // request that died before recording it: adopt it. Any other (another schedule's, the wizard's, the
            // CLI's) is another import's, whenever it was made, and the launch is busy.
            $active = $this->jobs->active((string) $row['templateId']);
            if (null === $active || null === $marker || $marker !== ($active['launch'] ?? null)) {
                $this->end($row, ['lastLaunch' => ['at' => self::iso($this->clock()), 'outcome' => 'busy']
                    + (null === $active ? [] : ['jobId' => $active['id']])]);
                return false;
            }
            $jobId = $active['id'];
        }
        $at = self::iso($this->clock());

        return $this->record($row, [
            'current'        => [
                'phase'     => 'job',
                'claimedAt' => $row['current']['claimedAt'] ?? $at,
                'jobId'     => $jobId,
            ],
            'lastLaunch'     => ['at' => $at, 'outcome' => 'started', 'jobId' => $jobId],
            'launchFailures' => 0,
            'lastImport'     => [
                'sha256'           => $fetch->sha256,
                'stagedId'         => $fetch->stagedId,
                'templateId'       => $row['templateId'],
                'templateRevision' => (int) $row['templateRevision'],
                'jobId'            => $jobId,
                'at'               => $at,
            ],
        ]);
    }

    /**
     * Records the launch's job on the newest row while the launch still holds its claim: a route's write during the
     * fetch (a rename, the Active switch) must not orphan the job. True when it was recorded.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $patch
     */
    private function record(array $row, array $patch): bool
    {
        $claimedAt = $row['current']['claimedAt'] ?? null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (null !== $this->schedules->write((string) $row['id'], (int) $row['version'], $patch)) {
                return true;
            }
            $newest = $this->schedules->find((string) $row['id']);
            if (null === $newest || ($newest['current']['claimedAt'] ?? null) !== $claimedAt) {
                // The schedule or its claim is gone; the job stays the template's, as any import's does.
                $this->logFailure($row, 'CLAIM_LOST', 'The launch\'s job could not be recorded on the schedule');
                return false;
            }
            $row = $newest;
        }

        return false;
    }

    /**
     * One chunk of the launch's job, within `$seconds`, and what its end does to the schedule (spec C12).
     *
     * @param array<string, mixed> $row
     */
    private function jobStep(array $row, float $seconds): bool
    {
        $jobId = (int) ($row['current']['jobId'] ?? 0);
        $started = $this->clock();
        $crashed = false;
        try {
            $status = $this->jobs->step($jobId, $seconds);
        } catch (Throwable $e) {
            $this->logFailure($row, 'JOB_FAILED', $e->getMessage());
            $status = 'failed';
            $crashed = true;
        }
        if (in_array($status, ['created', 'running', 'paused'], true)) {
            return true;
        }
        $patch = [];
        $last = $row['lastImport'];
        if ('completed' === $status && $jobId !== (int) ($last['jobId'] ?? 0)) {
            // A launch that kept its job after a crash never recorded what it imported: record it now (spec J15).
            $fetched = $this->jobs->fetched($jobId);
            if (null !== $fetched) {
                $patch['lastImport'] = $fetched + [
                    'templateId'       => $row['templateId'],
                    'templateRevision' => (int) $row['templateRevision'],
                    'jobId'            => $jobId,
                    'at'               => self::iso($this->clock()),
                ];
            }
        }
        $reason = match ($status) {
            // WordPress Task 27 (EmDash `runVerdict`): `TOO_FEW_RECORDS` is `too_few_records`, or an empty feed when
            // the count read nothing; any other failure is `job_failed`.
            'failed'    => $this->jobs->verdict($jobId) ?? 'job_failed',
            'cancelled' => 'cancelled',
            // Parity slice 8 (Ruling 37): an empty feed, or a refused missing phase; what it imported stays.
            'completed' => $this->jobs->verdict($jobId),
            default     => null,
        };
        if ('failed' === $status) {
            // The same content runs again once the cause is fixed.
            $patch['lastImport'] = null;
        }
        if (null !== $reason) {
            $patch += self::pausing($row, $reason, $this->clock(), $jobId);
        }
        $pausing = null !== $reason && $row['enabled'];
        if (null !== $this->notifier && ! $crashed) {
            // WordPress Task 27 (EmDash `notifyRun`): the run's recipients are told before the run is recorded, each
            // send recorded as it goes, so a request that dies in between tells no one twice. Out of time, the next
            // unit tells the rest, then records the run (Fix round 1, I2). An administrator's cancel is no pause to
            // alert about, as on EmDash, whose cancel route pauses first: the summary goes as asked (M1).
            $pause = $pausing && 'cancelled' !== $reason ? $reason : null;
            $left = $seconds - ($this->clock() - $started);
            if (! $this->notifier->jobFinished($jobId, $pause, $left, $pausing)) {
                return true;
            }
        }
        $written = $this->end($row, $patch, $status);
        if ($crashed && $pausing && null !== $written && null !== $this->notifier) {
            // Fix round 1 (M4): the job never finished, so there is no run to tell; the pause is told on its own.
            $this->notifier->stepCrashed((string) $row['id'], $jobId, (string) $reason);
        }

        return false;
    }

    /**
     * A failed launch (EmDash `failed`): its code on `lastLaunch`; a pause at once with `$reason`, else one more
     * failure in a row, which pauses `fetch_failed` at `LAUNCH_FAILURES_TO_PAUSE`. The recipients are alerted on the
     * first failure of its kind and on the pause (WordPress Task 27); `$sourceCode` is the reader's code for a source
     * it couldn't parse.
     *
     * @param array<string, mixed> $row
     */
    private function failed(array $row, string $code, ?string $reason, ?string $sourceCode = null): void
    {
        $now = $this->clock();
        $code = 1 === preg_match(self::CODE, $code) ? $code : 'INTERNAL_ERROR';
        $patch = ['lastLaunch' => ['at' => self::iso($now), 'outcome' => 'failed', 'errorCode' => $code]
            + (null === $sourceCode ? [] : ['sourceCode' => $sourceCode])];
        if (null === $reason) {
            $failures = (int) $row['launchFailures'] + 1;
            $patch['launchFailures'] = $failures;
            if ($failures >= self::LAUNCH_FAILURES_TO_PAUSE) {
                // Fix round 1 (M3): a streak ended by a source the reader can't parse pauses in words that fit it.
                $reason = null === $sourceCode ? 'fetch_failed' : 'source_unreadable';
            }
        }
        if (null !== $reason) {
            $patch += self::pausing($row, $reason, $now);
        }
        $written = $this->end($row, $patch);
        if (null !== $written && null !== $this->notifier) {
            // Paused by this write: not when a pause was already on it, or the schedule was already off.
            $pausedNow = isset($patch['pause']) && $row['enabled'] && $written['pause'] === $patch['pause'];
            $this->notifier->launchFailed(
                (string) $row['id'],
                $code,
                self::streakFailure($row),
                $pausedNow ? (string) $patch['pause']['reason'] : null,
                $sourceCode,
            );
        }
    }

    /**
     * The row's most recent failed launch in its current run of failures, for `AlertPolicy::shouldAlert` (EmDash
     * `streakFailure`); null when there is none. A launch that started a job, or found the feed unchanged, or a
     * switch back on resets `launchFailures`, so the failure after either is a first one. A busy launch between two
     * failures keeps the count while it replaces `lastLaunch`: the run goes on, as a fetch failure.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function streakFailure(array $row): ?array
    {
        if (0 === (int) $row['launchFailures']) {
            return null;
        }
        $last = $row['lastLaunch'];

        return is_array($last) && 'failed' === ($last['outcome'] ?? null)
            ? $last
            : ['at' => is_array($last) ? ($last['at'] ?? '') : '', 'outcome' => 'failed'];
    }

    /**
     * Ends the launch: no claim, no due mark; a launch that started or found nothing new resets the failures. Once
     * written, `RUN_FINISHED` is fired with `$finished` (the job's end status), else the outcome on `lastLaunch`.
     * Returns the row written, or null when the schedule is gone or every write lost.
     *
     * @param  array<string, mixed> $row
     * @param  array<string, mixed> $patch
     * @return array<string, mixed>|null
     */
    private function end(array $row, array $patch, ?string $finished = null): ?array
    {
        $outcome = $patch['lastLaunch']['outcome'] ?? null;
        if ('unchanged' === $outcome) {
            $patch['launchFailures'] = 0;
        }
        $patch += ['current' => null, 'due' => null];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $written = $this->schedules->write((string) $row['id'], (int) $row['version'], $patch);
            if (null !== $written) {
                $this->finished($written, $finished ?? (is_string($outcome) ? $outcome : 'failed'));
                return $written;
            }
            // A route changed the row meanwhile (a rename, a pause): end the launch on the newest row.
            $newest = $this->schedules->find((string) $row['id']);
            if (null === $newest) {
                return null;
            }
            if (isset($patch['pause']) && null !== $newest['pause']) {
                unset($patch['pause'], $patch['enabled'], $patch['nextRunAt']);
            }
            $row = $newest;
        }

        return null;
    }

    /**
     * Fires `RUN_FINISHED` for the launch that ended on `$row`. A listener that throws is logged, and the tick goes on.
     *
     * @param array<string, mixed> $row
     */
    private function finished(array $row, string $outcome): void
    {
        try {
            do_action(self::RUN_FINISHED, (string) $row['sourceId'], (string) $row['id'], $outcome);
        } catch (Throwable $e) {
            // The class only: the free core can't vouch that an add-on's message holds no token or upstream text.
            ($this->log)(sprintf(
                'Flux Importer: schedule %s: a listener of %s failed (%s)',
                $row['id'],
                self::RUN_FINISHED,
                $e::class,
            ));
        }
    }

    /**
     * The fields that pause a schedule, keeping a pause already on it (EmDash `pausedKeeping`).
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function pausing(array $row, string $reason, float $now, ?int $jobId = null): array
    {
        $patch = ['enabled' => false, 'nextRunAt' => null];
        if (null === $row['pause']) {
            $patch['pause'] = ['reason' => $reason, 'at' => self::iso($now)]
                + (null === $jobId ? [] : ['jobId' => $jobId]);
        }

        return $patch;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function logFailure(array $row, string $code, string $message): void
    {
        ($this->log)(sprintf('Flux Importer: schedule %s: launch failed (%s): %s', $row['id'], $code, $message));
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }

    public static function iso(float $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', (int) floor($seconds));
    }
}
