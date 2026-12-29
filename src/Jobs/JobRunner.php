<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Jobs;

use Closure;
use FluxImporter\Blocks\BlockLayout;
use FluxImporter\Blocks\FillContext;
use FluxImporter\Blocks\FillResult;
use FluxImporter\Blocks\PlaceholderFiller;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\JobException;
use FluxImporter\Importer\LinkResolver;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\StepBudget;
use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Media\MediaConfigError;
use FluxImporter\Media\MediaDeferred;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Media\RecordMedia;
use FluxImporter\Schedules\LockInterface;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Readers\CsvReader;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\MappedRecord;
use FluxImporter\Template\Problem;
use FluxImporter\Template\PublishedAt;
use FluxImporter\Template\PublishWarnings;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\ValueConverters;
use FluxImporter\Template\WordPressSite;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded

/**
 * EmDash's jobs on WordPress (spec J1-J12): `create()` checks a template against this site and its source and keeps
 * a snapshot of it; `step()` reads the source from the job's cursor, one record at a time within the step budget,
 * under the job's lease, and writes each record's row and the cursor after every record; `start()` turns a finished
 * dry run into its real run. A dry run plans every record and writes nothing.
 *
 * @phpstan-import-type Row from Journal
 * @phpstan-import-type Decision from RecordPlanner
 * @phpstan-type CreateOptions array{
 *     dryRun?: bool,
 *     publish?: bool,
 *     force?: bool,
 *     delimiter?: string|null,
 *     origin?: string,
 *     scheduleId?: string|null,
 *     launch?: string|null,
 *     dryRunOf?: int,
 *     missing?: mixed,
 *     missingUnset?: bool,
 *     minRecords?: mixed,
 *     onlyKey?: mixed,
 *     reuseStaged?: bool,
 *     template?: mixed,
 *     budgetMs?: int
 * }
 */
final class JobRunner
{
    /** A dry run untouched this long is cleared (EmDash's `DRY_RUN_IDLE_MS`, spec J12). */
    public const DRY_RUN_IDLE_MS = 3600000;

    /** A step's lease outlives its budget by this much, for a request PHP stopped without the shutdown running. */
    public const LEASE_GRACE_SECONDS = 30;

    /**
     * A step stops once the wall clock is this close to its lease's end, whatever budget its steady clock has left
     * (EmDash's `LEASE_MARGIN_MS`): the lease's grace less the media grace, one record's write and publish.
     */
    public const LEASE_MARGIN_SECONDS = 10;

    /** The transitions and the statuses each is allowed from (EmDash's `ALLOWED`). */
    private const ALLOWED = [
        'pause' => ['created', 'running'],
        'resume' => ['paused', 'failed'],
        'cancel' => ['created', 'running', 'paused', 'failed'],
    ];

    /** Who made a job; `agent` is an AI agent's, through the agent tools (parity slice 14). */
    private const ORIGINS = ['wizard', 'schedule', 'cli', 'api', 'agent'];

    /** The longest `onlyKey`: any key a template reads (EmDash's `ONLY_KEY_MAX`, Ruling 39). */
    public const ONLY_KEY_MAX = TemplateEngine::MAX_KEY_LENGTH;

    /** The job error of an `onlyKey` job whose file has no record with the key (EmDash's, in capitals on both). */
    public const KEY_NOT_FOUND = 'KEY_NOT_FOUND';

    /** A record whose post is open in the editor (Task 24d): EmDash's `LOCKED_MESSAGE`, `engine/batch.ts`. */
    public const LOCKED_MESSAGE = 'Not imported: the entry is being edited (locked)';

    /** How often a resume reads the job again when it changed under it. */
    private const TRANSITION_ATTEMPTS = 5;

    /** How long a create or a start waits for another one of the same template to finish inserting its job. */
    private const LOCK_WAIT_SECONDS = 1.0;

    /**
     * How long the job-create lock outlives a request that died holding it: the check and the insert it guards take
     * milliseconds (Ruling 27).
     */
    public const LOCK_TTL_SECONDS = 60;

    /** A template's job lock is the options row of this name plus the template id's MD5. */
    public const LOCK_PREFIX = 'flux_importer_job_lock_';

    /** @var Closure(): float */
    private Closure $clock;

    /** @var Closure(): float */
    private Closure $steady;

    /** @var array<string, string> Template names by id, for the job view. */
    private array $names = [];

    private ?Missing $missing = null;

    private readonly PlaceholderFiller $filler;

    private readonly LinkResolver $links;

    /**
     * A dry run's planned parents, gathered as its records are decided and read again from its rows at the start of
     * each step (Ruling 60, I-N1): the job, the seq read up to, and each entity's planned parent.
     *
     * @var array{job: int, through: int, parents: array<int, int>}|null
     */
    private ?array $plannedParents = null;

    /** @var array<int, list<array<string, mixed>>> Each job's block layout, parsed once (parity slice 10, spec B3). */
    private array $layouts = [];

    /** Whether the record just decided read a published date that named no timezone (template-format.md §11.1). */
    private bool $zoneless = false;

    /**
     * The child being processed (parity slice 15, template-format.md §13.3): its map, its parent's record (bound as
     * `$parent`), key, post (null for a dry run's planned create) and row seq. Null while a record is processed.
     *
     * @var array{map: string, parentValue: mixed, parentKey: string, parentId: ?int, parentSeq: int}|null
     */
    private ?array $childOf = null;

    /**
     * The maps a parent record being processed read (`TemplateEngine::mapsRead()`), for its row.
     *
     * @var array<string, string>|null
     */
    private ?array $parentMaps = null;

    /** Row seqs a job of a template with children keeps for each record read: its own, then its children's. */
    public const CHILD_SLOTS = 1024;

    /**
     * @param (Closure(): float)|null $clock  Unix seconds; `microtime(true)` by default. Leases and stored times.
     * @param MediaImporter|null      $media  Media from URLs (parity slice 9); without it, a record's media fails.
     * @param (Closure(): float)|null $steady A steady clock in seconds, for steps' budgets; `hrtime()` by default.
     *
     * `$refreshers` gives the refresher of a saved source's job, from the source's id and the refreshes the job made
     * so far (template-format.md §12.2, Wave 3); without it, no expiring link is refreshed.
     *
     * `$authorisers` gives the download authoriser of a saved source's job step, from the source's id, this runner's
     * wall clock (the one the step's media deadline and its stop point are on), that deadline and that stop point
     * (template-format.md §12.3, Wave 7); without it, no download asks for the source's credentials.
     *
     * @phpstan-param (Closure(string, int): \FluxImporter\Media\AttachmentRefresher)|null $refreshers
     * @phpstan-param (Closure(string, Closure, float, float): \FluxImporter\Media\DownloadAuthoriser)|null $authorisers
     */
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly RecordPlanner $planner,
        private readonly RecordWriter $writer,
        private readonly TemplateEngine $engine,
        private readonly ReaderFactory $readers,
        private readonly TemplateValidator $validator,
        private readonly FileRepository $files,
        private readonly SourceRepository $sources,
        private readonly StagedFiles $staged,
        private readonly LockInterface $lock,
        private readonly Journal $journal,
        private readonly Revert $revert,
        ?Closure $clock = null,
        private readonly ?MediaImporter $media = null,
        ?Closure $steady = null,
        private readonly ?Closure $refreshers = null,
        private readonly ?Closure $authorisers = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->steady = $steady ?? static fn (): float => ImportBudget::steadyNow();
        $this->filler = new PlaceholderFiller();
        $this->links = new LinkResolver();
    }

    /**
     * Creates a job of the template over the source and returns its id (spec J4). With `$templateId` `''`, the job runs
     * `$options['template']`, a template the caller holds (a one-off run, Task 15; EmDash's `CreateJobInput.template`):
     * it is checked as a saved one is, and no one-unfinished-job-per-template rule applies to it.
     *
     * WordPress Task 30 (EmDash Task 34): `reuseStaged` names a saved source's latest staged file, as every job of a
     * source does here (no job fetches), and refuses `no_staged_file` when there is none. `onlyKey` limits the job to
     * the records with that key: it runs no missing phase and takes no `minRecords`.
     *
     * @param CreateOptions $options
     * @throws JobException When the template, the options or the source can't be used.
     */
    public function create(string $templateId, JobSource $source, array $options = []): int
    {
        $row = '' === $templateId && array_key_exists('template', $options)
            ? self::oneOff($options['template'])
            : $this->templates->find($templateId);
        if (null === $row || ('' === $templateId && ! array_key_exists('template', $options))) {
            throw new JobException('template_not_found', 'Template not found', 404);
        }
        $template = $this->runnable($row);
        $dryRun = true === ($options['dryRun'] ?? false);
        $publish = $options['publish'] ?? true;
        if (! $publish && null !== $template->publishAt()) {
            throw new JobException(
                'invalid_options',
                'publish: false would write drafts, but the template schedules posts with publishAt',
                400,
            );
        }
        $missingLimit = self::missingLimit($template, $options);
        $minRecords = $options['minRecords'] ?? null;
        if (null !== $minRecords && null !== MinRecords::problem($minRecords)) {
            throw new JobException('invalid_options', MinRecords::RULE, 400);
        }
        $onlyKey = self::onlyKey($options['onlyKey'] ?? null);
        // A one-key job runs no missing phase, but it re-imports under the template's own rule: for the publish
        // warning it runs what the template runs.
        $guardLimit = $missingLimit;
        if (null !== $onlyKey) {
            // One key is never the whole feed, so its job runs no missing phase, and a count of the feed doesn't apply.
            $missingLimit = null === $missingLimit ? null : false;
            $minRecords = null;
        }
        $delimiter = $options['delimiter'] ?? null;
        $problem = null === $delimiter ? null : CsvReader::delimiterProblem($delimiter);
        if (null !== $problem) {
            throw new JobException('invalid_options', 'The options are invalid', 400, ['problems' => [$problem]]);
        }
        [$path, $stagedId, $sha256, $sourceDelimiter, $sourceRow] = $this->resolve(
            $source,
            true === ($options['reuseStaged'] ?? false),
        );
        $skipsMissing = is_array($missingLimit) && true === ($options['missingUnset'] ?? false)
            && ! array_key_exists('missing', $options);
        if (is_array($missingLimit) && ! $skipsMissing) {
            $this->refusePartialFeed($row['template'], $sourceRow);
        }
        $fetchedId = $stagedId;
        $delimiter ??= $sourceDelimiter;
        if (! $this->readers->has($template->format())) {
            throw new JobException('unsupported_format', sprintf(
                '%s files arrive in a later version of Flux Importer for WordPress',
                strtoupper($template->format()),
            ), 422);
        }
        $oneOff = '' === $templateId;
        if (! $dryRun && ! $oneOff) {
            $this->refuseActive($templateId);
        }

        $warnings = $this->validator->jobWarnings($template);
        // connectors.md §2.18.5 (D43, D50, D72): a saved `wordpress`, `shopify` or `woocommerce` source's job, or one
        // of a source in a draft mode, that publishes without the guard it runs (a provider's source only: an upload or
        // a file never loads the class).
        $guardKey = null === $sourceRow
            ? null
            : PublishWarnings::guardKeyOf((string) $sourceRow['kind'], $sourceRow['config'] ?? null);
        if (
            null !== $sourceRow && null !== $guardKey && UrlProvider::KIND !== $sourceRow['kind']
            && null !== PublishWarnings::guardOf((string) $sourceRow['kind'], $guardKey)
        ) {
            $publishWarning = PublishWarnings::forJob(
                $templateId,
                $row['template'],
                (bool) $publish,
                is_array($guardLimit) && ! $skipsMissing,
                (string) $sourceRow['kind'],
                $guardKey,
            );
            if (null !== $publishWarning) {
                $warnings[] = $publishWarning;
            }
        }
        // connectors.md D49: the warnings of the fetch whose file the job reads (`resolve()` reads the latest).
        $fetched = null === $sourceRow ? null : ($sourceRow['lastFetch'] ?? null);
        if ($fetched instanceof LastFetch && $fetched->stagedId === $fetchedId && null !== $fetched->warnings) {
            $warnings = array_merge($warnings, $fetched->warnings);
        }
        $layout = self::layoutOf($template);
        $converted = false;
        $recordTotal = null;
        $skipped = 0;
        if ('xlsx' === $template->format()) {
            [$stagedId, $columnsWarnings, $recordTotal, $skipped] = $this->convert($path, $template);
            $warnings = array_merge($warnings, $columnsWarnings);
            $path = null;
            $converted = true;
        } else {
            $this->checkSource($template, (string) $path, null === $delimiter ? [] : ['delimiter' => $delimiter]);
        }

        $origin = (string) ($options['origin'] ?? 'api');
        $insert = fn (): int => $this->jobs->insert([
            'kind' => 'import',
            'template_id' => $templateId,
            'template_revision' => (int) $row['revision'],
            'template' => $row['template'],
            'origin' => in_array($origin, self::ORIGINS, true) ? $origin : 'api',
            'schedule_id' => $options['scheduleId'] ?? null,
            'dry_run' => $dryRun,
            'dry_run_of' => $options['dryRunOf'] ?? null,
            'publish' => (bool) $publish,
            'force_run' => true === ($options['force'] ?? false),
            'source_kind' => $source->kind,
            'source_ref' => in_array($source->kind, [JobSource::FILE, JobSource::TEXT], true) ? '' : $source->id,
            'path' => $path,
            'staged_id' => $stagedId,
            'sha256' => $sha256,
            'converted' => $converted,
            'format' => $template->format(),
            'status' => 'created',
            'record_total' => $recordTotal,
            'counters' => JobCounters::of([], [] !== $template->children()),
            'warnings' => $warnings,
            'stats' => array_filter([
                'launch' => is_string($options['launch'] ?? null) ? $options['launch'] : null,
                'delimiter' => $delimiter,
                // The fetched file a converted workbook came from (a schedule's `lastImport`).
                'fetched' => $converted && JobSource::SOURCE === $source->kind ? $fetchedId : null,
                // A real import keeps a journal a rollback reads (parity slice 7, spec R3, R10).
                'journal' => $dryRun ? null : true,
                // Parity slice 8 (spec M7, M8): the missing phase's limit, and the sheet rows read without a key.
                'missingLimit' => $missingLimit,
                'skipped' => $skipped > 0 ? $skipped : null,
                // Parity slice 9 (spec I9): the upload limit, read once, as EmDash's `mediaMaxBytes`.
                'mediaMaxBytes' => (int) wp_max_upload_size(),
                // Parity slice 10 (spec B3): the block layout, read once; every record of the job uses it.
                'layout' => $layout,
                // Ruling 38: a schedule saved before it could choose never runs the phase until someone chooses.
                'missingSkip' => $skipsMissing ? Missing::UNCHOSEN_WARNING : null,
                // EmDash Task 30: below this many records the job fails before any write (`count()`).
                'minRecords' => MinRecords::of($minRecords),
                // WordPress Task 30: only the records with this key (`run()`); none is `KEY_NOT_FOUND`.
                'onlyKey' => $onlyKey,
                // Parity slice 14 (spec D9): an agent's time per step, in milliseconds; its real run inherits it.
                'budgetMs' => self::budgetMs($options['budgetMs'] ?? null),
                // Parity slice 15: a record's children take the row seqs after its own (`CHILD_SLOTS`).
                'childSlots' => [] === $template->children() ? null : self::CHILD_SLOTS,
            ], static fn (mixed $v): bool => null !== $v),
            'created_by' => get_current_user_id(),
        ]);
        try {
            // One unfinished real job per template (spec J4): checked again and inserted while no other create or
            // start of the template is between its check and its insert.
            $id = $dryRun || $oneOff
                ? $insert()
                : $this->exclusive($templateId, function () use ($templateId, $insert): int {
                    $this->refuseActive($templateId);
                    return $insert();
                });
            if (0 === $id) {
                throw new JobException('job_not_saved', 'The job could not be saved', 500);
            }
        } catch (JobException $e) {
            if ($converted && null !== $stagedId) {
                $this->staged->delete($stagedId);
            }
            throw $e;
        }

        return $id;
    }

    /**
     * The real run of a finished dry run (spec J11, EmDash's `startFromDryRun`): it claims the dry run, so a repeated
     * call returns the same job. `budgetMs` (parity slice 14) replaces the dry run's time per step.
     *
     * @param  array{budgetMs?: int} $options
     * @throws JobException When the dry run can't be started.
     */
    public function start(int $dryRunId, array $options = []): int
    {
        $dry = $this->jobs->find($dryRunId);
        if (null === $dry) {
            throw new JobException('job_not_found', 'Job not found', 404);
        }
        if (! $dry['dryRun']) {
            throw new JobException('not_a_dry_run', sprintf('Job %d is not a dry run', $dryRunId), 400);
        }
        if (null !== $dry['startedAs'] && null !== $this->jobs->find((int) $dry['startedAs'])) {
            return (int) $dry['startedAs'];
        }
        if ('completed' !== $dry['status']) {
            throw new JobException(
                'dry_run_incomplete',
                sprintf('Dry run %d is %s; only a completed dry run can be started', $dryRunId, $dry['status']),
                409,
                ['jobStatus' => $dry['status']],
            );
        }
        if (0 === (int) $dry['cursor']['seq']) {
            throw new JobException(
                'dry_run_empty',
                sprintf('Dry run %d read no record; there is nothing to import', $dryRunId),
                409,
            );
        }
        if (null === $this->path($dry)) {
            // EmDash Ruling 38: the real run imports the file its dry run read, or nothing; only a new dry run can be.
            throw new JobException(
                'no_staged_file',
                sprintf('The file dry run %d read is no longer stored; run the dry run again', $dryRunId),
                409,
            );
        }
        if ('' === (string) $dry['templateId']) {
            // A one-off run: no saved template to compare, but the site may have changed since the dry run.
            $this->runnable(self::oneOff(JsonValue::decodeTemplate((string) $dry['template'])));

            return $this->startLocked($dryRunId, $options);
        }
        $template = $this->templates->find((string) $dry['templateId']);
        if (null === $template) {
            throw new JobException('template_not_found', 'The dry run\'s template was deleted', 404);
        }
        if ((int) $template['revision'] !== (int) $dry['templateRevision']) {
            throw new JobException(
                'template_changed',
                'The template changed after the dry run; run the dry run again',
                409,
                ['revision' => (int) $template['revision']],
            );
        }
        // The site may have changed since the dry run (a plugin's post type or taxonomy gone), as EmDash's
        // `startFromDryRun` checks again through `createJob`.
        $this->runnable($template);

        return $this->exclusive((string) $dry['templateId'], fn (): int => $this->startLocked($dryRunId, $options));
    }

    /**
     * `start()`'s insert and claim, while no other create or start of the template is between its check and insert.
     *
     * @param  array{budgetMs?: int} $options
     * @throws JobException When another job of the template is unfinished.
     */
    private function startLocked(int $dryRunId, array $options = []): int
    {
        $dry = $this->jobs->find($dryRunId);
        if (null === $dry) {
            throw new JobException('job_not_found', 'Job not found', 404);
        }
        if (null !== $dry['startedAs'] && null !== $this->jobs->find((int) $dry['startedAs'])) {
            return (int) $dry['startedAs'];
        }
        if ('' !== (string) $dry['templateId']) {
            $this->refuseActive((string) $dry['templateId']);
        }
        $id = $this->jobs->insert([
            'kind' => 'import',
            'template_id' => $dry['templateId'],
            'template_revision' => $dry['templateRevision'],
            'template' => JsonValue::decodeTemplate((string) $dry['template']),
            'origin' => $dry['origin'],
            'schedule_id' => $dry['scheduleId'],
            'dry_run' => false,
            'dry_run_of' => $dryRunId,
            'publish' => $dry['publish'],
            'force_run' => $dry['force'],
            'source_kind' => $dry['sourceKind'],
            'source_ref' => $dry['sourceRef'],
            'path' => $dry['path'],
            'staged_id' => $dry['stagedId'],
            'sha256' => $dry['sha256'],
            'converted' => $dry['converted'],
            'format' => $dry['format'],
            'status' => 'created',
            'record_total' => (int) $dry['cursor']['seq'],
            'counters' => JobCounters::of([], isset($dry['stats']['childSlots'])),
            // The dry run's missing phase is its own: its warning and state stay with it.
            'warnings' => array_values(array_filter(
                (array) $dry['warnings'],
                static fn (mixed $w): bool => $w !== ($dry['stats']['missing']['warning'] ?? null),
            )),
            'stats' => ['journal' => true] + array_filter(
                ['budgetMs' => self::budgetMs($options['budgetMs'] ?? null)],
                static fn (mixed $v): bool => null !== $v,
            ) + array_diff_key(
                $dry['stats'],
                // The real run counts its records again (`count()`), as EmDash's real job does.
                ['launch' => true, 'announced' => true, 'run' => true, 'missing' => true, 'counted' => true]
                // Parity slice 15: where the dry run's children and child step were are its own too.
                + ['childCursor' => true, 'childListed' => true, 'childMissing' => true],
            ),
            'created_by' => get_current_user_id(),
        ]);
        if (0 === $id) {
            throw new JobException('job_not_saved', 'The job could not be saved', 500);
        }
        if (! $this->jobs->claim($dryRunId, $id)) {
            // Another call started it first: keep its job.
            $this->jobs->delete($id);
            $winner = $this->jobs->find($dryRunId)['startedAs'] ?? null;
            if (null === $winner) {
                throw new JobException('conflict', 'The dry run kept changing; try again', 409);
            }
            return (int) $winner;
        }

        return $id;
    }

    /**
     * One step of the job (spec J7): at most `StepBudget::seconds()`, or `$seconds` when less (a scheduler tick's
     * time left). A job another step is running, or one that isn't waiting or running, is returned as it is.
     *
     * The budget runs on the steady clock, so a wall clock that steps neither cuts the step short nor stretches it. The
     * lease is on the wall clock, as other requests read it, and the step stops `LEASE_MARGIN_SECONDS` before the
     * lease ends, even with budget left (EmDash #153 and #155).
     *
     * @throws JobException When the job doesn't exist.
     */
    public function step(int $jobId, ?float $seconds = null): JobProgress
    {
        $job = $this->jobs->find($jobId);
        if (null === $job) {
            throw new JobException('job_not_found', 'Job not found', 404);
        }
        if (! in_array($job['status'], ['created', 'running'], true)) {
            return self::progress($job, false);
        }
        $budgetSeconds = null === $seconds ? StepBudget::seconds() : min(StepBudget::seconds(), max(0.0, $seconds));
        $steadyStart = ($this->steady)();
        $now = (int) floor(($this->clock)());
        $holder = bin2hex(random_bytes(8));
        $expires = $now + (int) ceil($budgetSeconds) + self::LEASE_GRACE_SECONDS;
        if (! $this->jobs->acquireLease($jobId, $holder, $expires, $now)) {
            return self::progress($job, true, true);
        }
        $lease = new \ArrayObject(['held' => true]);
        $jobs = $this->jobs;
        register_shutdown_function(static function () use ($lease, $jobs, $jobId, $holder): void {
            // PHP stopped the request mid-step (max_execution_time, exit): the next step needn't wait for expiry.
            if (true === $lease['held']) {
                $jobs->releaseLease($jobId, $holder);
            }
        });
        try {
            return $this->run($job, $holder, $budgetSeconds, $steadyStart, $expires - self::LEASE_MARGIN_SECONDS);
        } finally {
            $lease['held'] = false;
            $this->jobs->releaseLease($jobId, $holder);
        }
    }

    /**
     * Steps the job until it ends (WP-CLI).
     *
     * @param  (callable(array<string, mixed>): void)|null $progress Called after each step with the job.
     * @return array<string, mixed>
     * @throws JobException When the job doesn't exist.
     */
    public function runToEnd(int $jobId, ?callable $progress = null): array
    {
        do {
            $step = $this->step($jobId);
            $job = (array) $this->get($jobId);
            if (null !== $progress) {
                $progress($job);
            }
        } while ($step->more);

        return $job;
    }

    /**
     * Pauses, resumes or cancels the job (EmDash's transitions, spec J3), and returns it.
     *
     * @return array<string, mixed>
     * @throws JobException `job_not_found`, or `invalid_transition` from a status the action isn't allowed from.
     */
    public function transition(int $jobId, string $action): array
    {
        $allowed = self::ALLOWED[$action] ?? [];
        $to = match ($action) {
            'pause' => 'paused',
            'resume' => 'running',
            default => 'cancelled',
        };
        // A resume writes the job's stats, so it writes over the version it read: a rollback's or retention's mark
        // that lands meanwhile is never lost (Ruling 30's review); it reads the job again and is refused.
        for ($attempt = 0; $attempt < self::TRANSITION_ATTEMPTS; ++$attempt) {
            $job = $this->jobs->find($jobId);
            if (null === $job) {
                throw new JobException('job_not_found', 'Job not found', 404);
            }
            $refusal = self::refusal($job, $action);
            if (null !== $refusal) {
                throw new JobException('invalid_transition', $refusal, 409, [
                    'jobStatus' => $job['status'],
                    'reason' => $refusal,
                ]);
            }
            if (! in_array($job['status'], $allowed, true)) {
                self::cannot($action, $job);
            }
            $patch = ['status' => $to];
            if ('resume' === $action) {
                // A new run of the job: its end is announced again (spec J13).
                $patch['error'] = null;
                $patch['stats'] = ['run' => self::runOf($job) + 1] + $job['stats'];
                $written = $this->jobs->writeAt($jobId, (int) $job['version'], $patch);
            } else {
                if ('cancel' === $action) {
                    $patch['finished_at'] = gmdate('Y-m-d H:i:s');
                }
                // Pause and cancel write the status alone, from any of their statuses, while steps run.
                $written = $this->jobs->update($jobId, $patch, null, $allowed);
                if (! $written) {
                    self::cannot($action, $this->jobs->find($jobId) ?? $job);
                }
            }
            if (! $written) {
                continue;
            }
            if ('cancel' === $action) {
                $this->settle($jobId);
            }
            $after = (array) $this->jobs->find($jobId);
            if ('cancel' === $action) {
                // Cancelling a failed job ends no run: its failure was announced.
                $this->finished($after, 'failed' !== $job['status']);
            }

            return $this->view($after);
        }
        $reason = 'The job kept changing; try again';
        throw new JobException('invalid_transition', $reason, 409, ['reason' => $reason]);
    }

    /**
     * Refuses an action the job's status doesn't allow.
     *
     * @param  array<string, mixed> $job
     * @throws JobException Always: `invalid_transition`.
     */
    private static function cannot(string $action, array $job): never
    {
        throw new JobException(
            'invalid_transition',
            sprintf('Cannot %s a %s%s job', $action, $job['status'], $job['dryRun'] ? ' dry-run' : ''),
            409,
            ['jobStatus' => $job['status']],
        );
    }

    /**
     * Why a transition is refused whatever the job's status (parity slice 7, spec R10, R13): a rollback can't be
     * cancelled, and an import a rollback undid, or one being pruned, can't be resumed.
     *
     * @param array<string, mixed> $job
     */
    private static function refusal(array $job, string $action): ?string
    {
        if ('cancel' === $action && 'rollback' === $job['kind']) {
            return 'A half-done rollback can\'t be undone cleanly; continue it';
        }
        if ('resume' === $action && isset($job['stats']['rolledBackBy'])) {
            return 'The import was rolled back; run it again instead';
        }
        if ('resume' === $action && true === ($job['stats']['purging'] ?? false)) {
            return 'The job is past the retention period and being deleted';
        }

        return null;
    }

    /**
     * The job as the routes show it (spec J16), or null.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $jobId): ?array
    {
        $job = $this->jobs->find($jobId);

        return null === $job ? null : $this->view($job);
    }

    /**
     * The template the job runs, as its snapshot holds it (empty objects kept), or null without the job.
     */
    public function template(int $jobId): mixed
    {
        $job = $this->jobs->find($jobId);

        return null === $job ? null : JsonValue::decodeTemplate((string) $job['template']);
    }

    /**
     * Real jobs or dry runs, newest first.
     *
     * @return array{items: list<array<string, mixed>>, hasMore: bool, total: int}
     */
    public function page(bool $dryRun, int $before, int $limit): array
    {
        $page = $this->jobs->page($dryRun, $before, $limit);
        $latest = [];
        $page['items'] = array_map(function (array $job) use ($dryRun, &$latest): array {
            $view = $this->view($job);
            if (! $dryRun) {
                // WordPress Task 30 (EmDash's `stagedFileOf`): Run again on the same file reads the very file it read.
                $view['staged'] = $this->staged($job, $latest);
            }
            return $view;
        }, $page['items']);

        return $page;
    }

    /**
     * Whether an import's file is still its saved source's latest staged file, so a re-run (`reuseStaged`) reads the
     * file it read. A converted workbook's job is matched by the workbook it was converted from. Each source is read
     * once per list, through `$latest`.
     *
     * @param array<string, mixed>        $job
     * @param array<string, string|false> $latest The latest staged id of each source read, or false for none.
     */
    private function staged(array $job, array &$latest): bool
    {
        if ('import' !== $job['kind'] || JobSource::SOURCE !== $job['sourceKind']) {
            return false;
        }
        $sourceId = (string) $job['sourceRef'];
        if (! array_key_exists($sourceId, $latest)) {
            $fetch = $this->sources->find($sourceId)['lastFetch'] ?? null;
            $latest[$sourceId] = $fetch instanceof LastFetch && $this->staged->exists($fetch->stagedId)
                ? $fetch->stagedId
                : false;
        }
        $file = $job['converted'] ? ($job['stats']['fetched'] ?? null) : $job['stagedId'];

        return is_string($file) && $file === $latest[$sourceId];
    }

    /**
     * The template's unfinished real job, if any: its id, when it was created, and the schedule launch's marker it
     * was created with (spec J15).
     *
     * @return array{id: int, createdAt: string, launch: ?string}|null
     */
    public function active(string $templateId): ?array
    {
        $job = $this->jobs->activeReal($templateId);

        return null === $job ? null : [
            'id' => (int) $job['id'],
            'createdAt' => (string) $job['createdAt'],
            'launch' => is_string($job['stats']['launch'] ?? null) ? $job['stats']['launch'] : null,
        ];
    }

    /**
     * Deletes the dry runs untouched for `DRY_RUN_IDLE_MS`, with their rows and the files only they read (spec J12).
     * Returns how many went.
     */
    public function clearDryRuns(int $limit = 20): int
    {
        $now = ($this->clock)();
        $cutoff = gmdate('Y-m-d H:i:s', (int) floor($now - self::DRY_RUN_IDLE_MS / 1000));
        $cleared = 0;
        foreach ($this->jobs->idleDryRuns($cutoff, (int) floor($now), $limit) as $dry) {
            // Checked again on the row as it is now: a step or a start may have used it since it was read.
            if (! $this->jobs->deleteIdleDryRun((int) $dry['id'], $cutoff, (int) floor($now))) {
                continue;
            }
            $this->records->deleteJob((int) $dry['id']);
            $this->release($dry);
            ++$cleared;
        }

        return $cleared;
    }

    /**
     * @throws JobException `job_in_progress` while the template has an unfinished real job.
     */
    private function refuseActive(string $templateId): void
    {
        if (null !== $this->jobs->activeReal($templateId)) {
            throw new JobException(
                'job_in_progress',
                'A job of this template is already waiting, running or paused',
                409,
            );
        }
    }

    /**
     * Runs `$fn` under the template's job lock, waiting up to `LOCK_WAIT_SECONDS` for it.
     *
     * @template T
     * @param  Closure(): T $fn
     * @return T
     * @throws JobException `job_in_progress` when the lock stays taken.
     */
    private function exclusive(string $templateId, Closure $fn): mixed
    {
        $name = self::LOCK_PREFIX . md5($templateId);
        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        $token = $this->lock->acquire($name);
        while (null === $token) {
            if (microtime(true) >= $deadline) {
                throw new JobException(
                    'job_in_progress',
                    'A job of this template is being created; try again',
                    409,
                );
            }
            usleep(25000);
            $token = $this->lock->acquire($name);
        }
        try {
            return $fn();
        } finally {
            $this->lock->release($name, $token);
        }
    }

    /**
     * Why a template in the remap state (parity slice 5, T6) can't run: a WordPress-only refusal, since EmDash saves
     * no such template.
     */
    public static function needsRemapMessage(string $name): string
    {
        return sprintf(
            'Template %s needs re-mapping: choose its target and where each field goes, then save it',
            $name,
        );
    }

    /**
     * The step under the lease: the records from the cursor until the budget is spent, the wall clock reaches
     * `$stopAt` (Unix seconds) or the source ends. `$steadyStart` is the step's start on the steady clock.
     *
     * @param array<string, mixed> $job
     */
    private function run(array $job, string $holder, float $seconds, float $steadyStart, int $stopAt): JobProgress
    {
        $id = (int) $job['id'];
        $this->plannedParents = null;
        if ('created' === $job['status']) {
            $started = ['status' => 'running', 'started_at' => gmdate('Y-m-d H:i:s')];
            if (! $this->jobs->update($id, $started, $holder, ['created'])) {
                // Paused or cancelled as the step began: it writes nothing.
                return self::progress((array) $this->jobs->find($id), false);
            }
            $job['status'] = 'running';
        }
        try {
            $template = Template::fromValidated(self::object(JsonValue::decodeTemplate((string) $job['template'])));
        } catch (Throwable $e) {
            $message = 'The job\'s template can\'t be read: ' . $e->getMessage();
            return $this->fail($job, $holder, 'invalid_template', $message);
        }
        if ('rollback' === $job['kind']) {
            return $this->rollback($job, $template, $holder, $seconds, $stopAt);
        }
        if (in_array($job['stats']['missing']['stage'] ?? null, ['count', 'act'], true)) {
            // The missing phase (parity slice 8) reads posts, not the source.
            $budget = $this->budget($seconds, $stopAt);
            return $this->missingStep($job, $template, $holder, $budget, $job['counters']);
        }
        if (in_array($job['stats']['childMissing']['stage'] ?? null, ['count', 'act'], true)) {
            // Parity slice 15 (template-format.md §13.4): the child step, after the missing phase.
            return $this->childStep($job, $template, $holder, $this->budget($seconds, $stopAt), $job['counters']);
        }
        $path = $this->path($job);
        if (null === $path) {
            return $this->fail($job, $holder, 'source_missing', 'The file this job reads is no longer stored');
        }
        $options = [
            'startOffset' => (int) $job['cursor']['offset'],
            'startSeq' => (int) $job['cursor']['seq'],
        ];
        if (is_string($job['stats']['delimiter'] ?? null)) {
            $options['delimiter'] = $job['stats']['delimiter'];
        }
        if ($job['converted']) {
            $options['converted'] = true;
        }
        $budget = $this->budget($seconds, $stopAt);
        $min = MinRecords::of($job['stats']['minRecords'] ?? null);
        if (null !== $min) {
            // EmDash Task 30: the count comes first, so a source below the minimum writes nothing.
            $counted = $this->count($job, $template, $holder, $budget, $path, $options, $min);
            if ($counted instanceof JobProgress) {
                return $counted;
            }
            $job = $counted;
        }
        $reader = $this->readers->for((string) $job['format']);
        $ctx = self::context($template, (bool) $job['publish']);
        $counters = $job['counters'];
        $read = (int) $job['cursor']['seq'];
        // Parity slice 9 (spec I10): downloads may run 20 s past the step's budget, within its lease, which counts from
        // the step's start as this does (fix round 1, M4). The budget's deadline is on the steady clock; the wall
        // clock's stop time caps it, as EmDash's `leaseDeadline` does.
        $media = $this->media?->session(
            $id,
            true === ($job['stats']['journal'] ?? false),
            (int) ($job['createdBy'] ?? 0),
            (int) ($job['stats']['mediaMaxBytes'] ?? wp_max_upload_size()),
            (float) $stopAt,
            (bool) $job['dryRun'],
            $steadyStart + $seconds + MediaImporter::DEADLINE_GRACE_SECONDS,
        );
        $refresher = null;
        $sourced = JobSource::SOURCE === $job['sourceKind'] && ! $job['dryRun'];
        if (null !== $media && null !== $this->refreshers && $sourced) {
            // Wave 3: the job's source provider refreshes expiring attachment links, at most
            // `AttachmentRefresher::MAX` times over the job's steps (the count is kept in the job's stats).
            $refresher = ($this->refreshers)((string) $job['sourceRef'], (int) ($job['stats']['refreshes'] ?? 0));
            $media->refreshWith($refresher);
        }
        if (null !== $media && null !== $this->authorisers && $sourced) {
            // Wave 7: the job's source provider supplies the headers of downloads that need its credentials, for
            // this step only. The step's media deadline on the wall clock: the session's steady one, capped at the
            // stop point.
            $mediaLeft = $steadyStart + $seconds + MediaImporter::DEADLINE_GRACE_SECONDS - ($this->steady)();
            $media->authoriseWith(($this->authorisers)(
                (string) $job['sourceRef'],
                $this->clock,
                min((float) $stopAt, ($this->clock)() + $mediaLeft),
                (float) $stopAt,
            ));
        }
        $carried = $job['stats']['mediaCarried'] ?? null;
        if (null !== $media && is_array($carried) && is_array($carried['failed'] ?? null)) {
            $media->carry((int) ($carried['seq'] ?? -1), self::failures($carried['failed']));
        }
        $onlyKey = is_string($job['stats']['onlyKey'] ?? null) ? $job['stats']['onlyKey'] : null;
        // Where the records an `onlyKey` job read past end: kept with the next row, or when the step ends.
        $passed = null;
        $slots = self::slots($job);
        $hasChildren = [] !== $template->children();

        foreach ($reader->records($path, $template->source(), $options) as $seq => $value) {
            if ($value instanceof ReaderError && $value->fatal) {
                $job['counters'] = $counters;
                $this->keepCursor($id, $holder, $passed);
                return $this->fail($job, $holder, $value->code, $value->message);
            }
            // Parity slice 15: a parent whose children an earlier step stopped in is written, and counted, already.
            $resumed = $job['stats']['childCursor'] ?? null;
            $resumed = is_array($resumed) && (int) ($resumed['seq'] ?? -1) === (int) $seq ? $resumed : null;
            if (null === $resumed && null !== $onlyKey && $this->otherKey($template, $value, $onlyKey)) {
                // EmDash's `otherKey`: a record without the key is read past, with no row and no counter.
                $passed = $reader->position();
                $read = (int) $passed['seq'];
                if ($budget->exhausted()) {
                    if (! $this->keepCursor($id, $holder, $passed)) {
                        return self::progress((array) $this->jobs->find($id), false);
                    }
                    $job = (array) $this->jobs->find($id);
                    return self::progress($job, 'running' === $job['status']);
                }
                continue;
            }
            $passed = null;
            $this->zoneless = false;
            $rowSeq = (int) $seq * $slots;
            try {
                $counter = null === $resumed ? $this->record($job, $template, $ctx, $rowSeq, $value, $media) : null;
            } catch (MediaDeferred $e) {
                // The record waits for the next step, which reads it again (EmDash's `MediaDeferred`), with what failed
                // for good (fix round 1, I2).
                $job['stats']['mediaCarried'] = ['seq' => $rowSeq, 'failed' => $e->failed];
                if (null !== $refresher) {
                    $job['stats']['refreshes'] = $refresher->made();
                }
                $saved = $this->jobs->update(
                    $id,
                    ['counters' => $counters, 'stats' => $job['stats']],
                    $holder,
                    ['running'],
                );
                $job = (array) $this->jobs->find($id);
                return self::progress($job, $saved && 'running' === $job['status']);
            } catch (MediaConfigError $e) {
                $job['counters'] = $counters;
                return $this->fail($job, $holder, MediaConfigError::CODE, $e->getMessage());
            }
            if (null !== $counter) {
                $counters[$counter] = ($counters[$counter] ?? 0) + 1;
            }
            $parent = $hasChildren ? $this->records->find($id, $rowSeq) : null;
            if (null !== $parent && self::parentWrote($parent)) {
                // Template-format.md §13.3: the parent's children, each one unit of the step, after the parent.
                $stopped = $this->children(
                    $job,
                    $template,
                    $ctx,
                    (int) $seq,
                    $value,
                    $parent,
                    null === $resumed ? 0 : (int) ($resumed['next'] ?? 0),
                    null === $resumed,
                    $media,
                    $budget,
                    $counters,
                    $holder,
                    $refresher,
                );
                if (null !== $stopped) {
                    return $stopped;
                }
            }
            $at = $reader->position();
            $read = (int) $at['seq'];
            $patch = [
                'cursor_offset' => $at['offset'],
                'cursor_seq' => $at['seq'],
                'counters' => $counters,
            ];
            if (array_key_exists('childCursor', $job['stats'])) {
                unset($job['stats']['childCursor']);
                $patch['stats'] = $job['stats'];
            }
            if (null !== $refresher && $refresher->made() !== (int) ($job['stats']['refreshes'] ?? 0)) {
                $job['stats']['refreshes'] = $refresher->made();
                $patch['stats'] = $job['stats'];
            }
            if ($this->zoneless && ! in_array(PublishedAt::NO_TIMEZONE_WARNING, (array) $job['warnings'], true)) {
                // D17: the job is told once, in a dry run too.
                $job['warnings'] = array_merge((array) $job['warnings'], [PublishedAt::NO_TIMEZONE_WARNING]);
                $patch['warnings'] = $job['warnings'];
            }
            $saved = $this->jobs->update($id, $patch, $holder, ['running']);
            if (! $saved) {
                // Paused, cancelled or taken over meanwhile: the row is final, and the next step counts it.
                return self::progress((array) $this->jobs->find($id), false);
            }
            if (0 === ($at['seq'] % 10) && wp_cache_supports('flush_runtime')) {
                wp_cache_flush_runtime();
            }
            if ($budget->exhausted()) {
                $job = (array) $this->jobs->find($id);
                return self::progress($job, 'running' === $job['status']);
            }
        }

        if (! $this->keepCursor($id, $holder, $passed)) {
            return self::progress((array) $this->jobs->find($id), false);
        }
        if (null !== $onlyKey && 0 === self::rowsOf($counters)) {
            $job['counters'] = $counters;
            return $this->fail($job, $holder, self::KEY_NOT_FOUND, sprintf(
                'No record in the file has the key "%s"',
                $onlyKey,
            ));
        }

        // Parity slice 8 (spec M8, M9): a completed first pass enters the missing phase, or completes.
        $limit = $job['stats']['missingLimit'] ?? null;
        if (is_array($limit)) {
            $whole = Missing::wholeFeed($job);
            $unkeyed = $this->records->unkeyed($id, $read * $slots) + (int) ($job['stats']['skipped'] ?? 0);
            $entry = null === $whole
                ? Missing::entry(['maxPercent' => (int) ($limit['maxPercent'] ?? 0)], $unkeyed, $counters)
                : ['enter' => false, 'warning' => $whole];
            if ($entry['enter']) {
                $job['stats'] = ['missing' => Missing::start($read * $slots)] + $job['stats'];
                if (! $this->jobs->update($id, ['stats' => $job['stats']], $holder, ['running'])) {
                    return self::progress((array) $this->jobs->find($id), false);
                }
                return $this->missingStep($job, $template, $holder, $budget, $counters);
            }
            if (null !== $entry['warning']) {
                $skipped = Missing::skipped($read * $slots, $entry['warning']);
                return $this->afterMissing($job, $template, $holder, $budget, $counters, $skipped);
            }
        }

        return $this->afterMissing($job, $template, $holder, $budget, $counters, null);
    }

    /**
     * After the missing phase, or a first pass that had none: the child step when the template's children leave
     * (template-format.md §13.4 "When"), else the job completes. Not for an agent's job, which never removes.
     *
     * @param array<string, mixed>      $job
     * @param array<string, int>        $counters
     * @param array<string, mixed>|null $missing The missing phase's last state, when it had one.
     */
    private function afterMissing(
        array $job,
        Template $template,
        string $holder,
        ImportBudget $budget,
        array $counters,
        ?array $missing
    ): JobProgress {
        if ('agent' === $job['origin'] || [] === ChildMissing::removingMaps($template)) {
            return $this->complete($job, $holder, $counters, $missing);
        }
        $id = (int) $job['id'];
        $now = (array) $this->jobs->find($id);
        $stats = $now['stats'];
        $warnings = (array) $now['warnings'];
        if (null !== $missing) {
            $stats = ['missing' => $missing] + $stats;
            if (is_string($missing['warning'] ?? null) && ! in_array($missing['warning'], $warnings, true)) {
                $warnings[] = $missing['warning'];
            }
        }
        $firstPass = (int) $now['cursor']['seq'] * self::slots($now);
        $missingEnd = null === $missing ? 0 : (int) $missing['fromSeq'] + (int) $missing['rows'] * Missing::block($now);
        $stats['childMissing'] = ChildMissing::start(max($firstPass, $missingEnd), $firstPass);
        $patch = ['counters' => $counters, 'stats' => $stats, 'warnings' => $warnings];
        if (! $this->jobs->update($id, $patch, $holder, ['running'])) {
            return self::progress((array) $this->jobs->find($id), false);
        }

        return $this->childStep((array) $this->jobs->find($id), $template, $holder, $budget, $counters);
    }

    /**
     * The child step's work (template-format.md §13.4), within the budget left; completes the job once done.
     *
     * @param array<string, mixed> $job
     * @param array<string, int>   $counters
     */
    private function childStep(
        array $job,
        Template $template,
        string $holder,
        ImportBudget $budget,
        array $counters
    ): JobProgress {
        $id = (int) $job['id'];
        $this->missing ??= new Missing($GLOBALS['wpdb'], $this->records, $this->journal, $this->planner);
        $step = new ChildMissing($this->records, $this->missing);
        $save = function (array $c, array $counters, array $warnings) use ($id, $holder, &$job): bool {
            $job['stats'] = ['childMissing' => $c] + $job['stats'];
            $job['warnings'] = $warnings;
            return $this->jobs->update($id, [
                'counters' => $counters,
                'stats' => $job['stats'],
                'warnings' => $warnings,
            ], $holder, ['running']);
        };
        $result = $step->run($job, $template, $job['stats']['childMissing'], $counters, $budget, $save);
        if ($result['stopped'] || ! $result['done']) {
            $now = (array) $this->jobs->find($id);
            if ($result['stopped'] && in_array($now['status'], ['cancelled', 'failed'], true)) {
                $this->settleHeld($now, $holder);
                $now = (array) $this->jobs->find($id);
            }
            return self::progress($now, ! $result['stopped'] && 'running' === $now['status']);
        }

        return $this->complete((array) $this->jobs->find($id), $holder, $result['counters'], null);
    }

    /**
     * Row seqs a record read takes (parity slice 15): `CHILD_SLOTS` for a job of a template with children, whose
     * record `n` has the row `n × CHILD_SLOTS` and its children the rows after it; 1 for any other job.
     *
     * @param array<string, mixed> $job
     */
    public static function slots(array $job): int
    {
        return max(1, (int) ($job['stats']['childSlots'] ?? 1));
    }

    /**
     * Whether a parent's row wrote or matched its entry (template-format.md §13.2, EmDash's `parentWrote`): created,
     * updated or unchanged, or a dry run's plan to; only then are its children written.
     */
    public static function parentWrote(RecordRow $row): bool
    {
        if (in_array($row->status, [RecordRow::CREATED, RecordRow::UPDATED, RecordRow::UNCHANGED], true)) {
            return true;
        }

        return RecordRow::PLANNED === $row->status && in_array($row->action, ['create', 'update', 'unchanged'], true);
    }

    /**
     * The children of the record `$value` read at `$seq`, whose row `$parent` wrote or matched its entry (template-
     * format.md §13.3, EmDash's `processChildren`), from the child at `$from`: each one unit of the step, saved and
     * counted as it ends. Where they stop is the job's `stats.childCursor`, `{seq, next}`, so the next step writes the
     * child `next` first and never the parent again. Returns the step's progress when it stops, null once every child
     * is done. `$tookUnit`: the step wrote the parent, so its budget may already be spent.
     *
     * @param array<string, mixed> $job
     * @param array<string, int>   $counters
     */
    private function children(
        array &$job,
        Template $template,
        MapContext $ctx,
        int $seq,
        mixed $value,
        RecordRow $parent,
        int $from,
        bool $tookUnit,
        ?MediaImporter $media,
        ImportBudget $budget,
        array &$counters,
        string $holder,
        ?AttachmentRefresher $refresher
    ): ?JobProgress {
        $id = (int) $job['id'];
        $read = $this->engine->children($template, $value);
        if (! $read['ok']) {
            // The parent's row read the same children and failed: never reached.
            return null;
        }
        $slots = self::slots($job);
        $listed = array_values(array_map('strval', (array) ($job['stats']['childListed'] ?? [])));
        foreach ($read['lists'] as $name => $items) {
            if (null !== $items && [] !== $items && ! in_array($name, $listed, true)) {
                // §13.4 "An empty map": a map some record listed a child of.
                $listed[] = $name;
            }
        }
        $job['stats']['childListed'] = $listed;
        $zoneless = $this->zoneless;
        $save = function (
            int $next,
            ?array $carried = null
        ) use (
            &$job,
            &$counters,
            &$zoneless,
            $id,
            $seq,
            $holder,
            $refresher,
        ): bool {
            $job['stats']['childCursor'] = ['seq' => $seq, 'next' => $next];
            if (null !== $carried) {
                $job['stats']['mediaCarried'] = $carried;
            }
            if (null !== $refresher) {
                $job['stats']['refreshes'] = $refresher->made();
            }
            if ($zoneless && ! in_array(PublishedAt::NO_TIMEZONE_WARNING, (array) $job['warnings'], true)) {
                $job['warnings'] = array_merge((array) $job['warnings'], [PublishedAt::NO_TIMEZONE_WARNING]);
            }
            return $this->jobs->update($id, [
                'counters' => $counters,
                'stats' => $job['stats'],
                'warnings' => $job['warnings'],
            ], $holder, ['running']);
        };
        $items = $read['items'];
        $total = count($items);
        for ($i = $from; $i < $total; ++$i) {
            if ($i === $from && ! $save($i)) {
                return self::progress((array) $this->jobs->find($id), false);
            }
            // A step does at least one unit: a resumed parent's first child is written whatever the budget.
            if (($tookUnit || $i > $from) && $budget->exhausted()) {
                $job = (array) $this->jobs->find($id);
                return self::progress($job, 'running' === $job['status']);
            }
            $item = $items[$i];
            $childSeq = $seq * $slots + $item['index'] + 1;
            $this->childOf = [
                'map' => $item['map'],
                'parentValue' => $value,
                'parentKey' => (string) $parent->sourceKey,
                'parentId' => $parent->entityId,
                'parentSeq' => $seq * $slots,
            ];
            $this->zoneless = false;
            try {
                $counter = RecordRow::childCounter(
                    $this->record($job, $template->child($item['map']), $ctx, $childSeq, $item['item'], $media),
                );
            } catch (MediaDeferred $e) {
                // The child waits for the next step, which writes it first (EmDash's `processChildren`).
                $saved = $save($i, ['seq' => $childSeq, 'failed' => $e->failed]);
                $job = (array) $this->jobs->find($id);
                return self::progress($job, $saved && 'running' === $job['status']);
            } catch (MediaConfigError $e) {
                $job['counters'] = $counters;
                return $this->fail($job, $holder, MediaConfigError::CODE, $e->getMessage());
            } finally {
                $this->childOf = null;
            }
            $zoneless = $zoneless || $this->zoneless;
            if (null !== $counter) {
                $counters[$counter] = ($counters[$counter] ?? 0) + 1;
            }
            if (! $save($i + 1)) {
                return self::progress((array) $this->jobs->find($id), false);
            }
            if (0 === ($i % 10) && wp_cache_supports('flush_runtime')) {
                wp_cache_flush_runtime();
            }
        }
        $this->zoneless = $zoneless;

        return null;
    }

    /**
     * A started budget of `$seconds` on the steady clock, which also ends once the wall clock reaches `$stopAt`.
     */
    private function budget(float $seconds, int $stopAt): ImportBudget
    {
        $budget = new ImportBudget($this->steady, null, null, $seconds, $this->clock);
        $budget->start($seconds, (float) $stopAt);

        return $budget;
    }

    /**
     * Whether an `onlyKey` job reads past the record (EmDash's `otherKey`): the reader couldn't read it, or its key
     * can't be read or is another. A record with the key goes through `record()`, its filter included.
     */
    private function otherKey(Template $template, mixed $value, string $onlyKey): bool
    {
        return $value instanceof ReaderError || $this->engine->keyOf($template, $value) !== $onlyKey;
    }

    /**
     * Keeps the cursor where the records an `onlyKey` job read past end; true when there is none to keep.
     *
     * @param array{offset: int, seq: int}|null $at
     */
    private function keepCursor(int $id, string $holder, ?array $at): bool
    {
        if (null === $at) {
            return true;
        }

        return $this->jobs->update(
            $id,
            ['cursor_offset' => $at['offset'], 'cursor_seq' => $at['seq']],
            $holder,
            ['running'],
        );
    }

    /**
     * The records a pass gave a row (EmDash's `rowsOf`).
     *
     * @param array<string, int> $counters
     */
    private static function rowsOf(array $counters): int
    {
        $rows = 0;
        foreach (['created', 'updated', 'unchanged', 'locked', 'conflict', 'failed', 'filtered'] as $counter) {
            $rows += (int) ($counters[$counter] ?? 0);
        }

        return $rows;
    }

    /**
     * The job option `onlyKey` (EmDash's `checkOnlyKey`, as its route reads it: trimmed), or null without one.
     *
     * @throws JobException `invalid_options` when it is not text of 1 to `ONLY_KEY_MAX` characters.
     */
    private static function onlyKey(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        $key = is_string($value) ? ValueConverters::jsTrim($value) : '';
        $length = ValueConverters::utf16Length($key);
        if ($length < 1 || $length > self::ONLY_KEY_MAX) {
            throw new JobException(
                'invalid_options',
                sprintf('onlyKey must be 1-%d characters', self::ONLY_KEY_MAX),
                400,
            );
        }

        return $key;
    }

    /**
     * The `minRecords` count (EmDash Task 30, `engine/batch.ts` `countPass`), before the first write: reads the source
     * from where it stopped with the job's reader and counts the records the template's filter keeps (a record the
     * reader or the filter fails is not counted). It stops at `$min`, so it never reads past it, and keeps its place in
     * the job's `stats.counted` when the step's budget ends it: the per-record budget check bounds it, as it bounds
     * the import's own records (`StepBudget`). The end of the source below `$min` fails the job with `TOO_FEW_RECORDS`.
     *
     * Returns the job, with its count saved, once the count reaches `$min`, so the step goes on to import within the
     * budget left; otherwise the step's progress.
     *
     * @param  array<string, mixed> $job
     * @param  array<string, mixed> $options The reader's options at the job's cursor.
     * @return array<string, mixed>|JobProgress
     */
    private function count(
        array $job,
        Template $template,
        string $holder,
        ImportBudget $budget,
        string $path,
        array $options,
        int $min
    ): array|JobProgress {
        $id = (int) $job['id'];
        $saved = $job['stats']['counted'] ?? null;
        $at = is_array($saved)
            ? ['offset' => (int) $saved['offset'], 'seq' => (int) $saved['seq'], 'records' => (int) $saved['records']]
            : ['offset' => (int) $options['startOffset'], 'seq' => (int) $options['startSeq'], 'records' => 0];
        if ($at['records'] >= $min) {
            return $job;
        }
        $save = function (array $at) use (&$job, $id, $holder): bool {
            $job['stats'] = ['counted' => $at] + $job['stats'];
            return $this->jobs->update($id, ['stats' => $job['stats']], $holder, ['running']);
        };
        $reader = $this->readers->for((string) $job['format']);
        $from = ['startOffset' => $at['offset'], 'startSeq' => $at['seq']] + $options;
        foreach ($reader->records($path, $template->source(), $from) as $value) {
            if ($value instanceof ReaderError && $value->fatal) {
                $save($at);
                return $this->fail($job, $holder, $value->code, $value->message);
            }
            $kept = ! $value instanceof ReaderError && $this->engine->keeps($template, $value);
            $next = $reader->position();
            $at = [
                'offset' => (int) $next['offset'],
                'seq' => (int) $next['seq'],
                'records' => $at['records'] + ($kept ? 1 : 0),
            ];
            if ($at['records'] >= $min) {
                return $save($at) ? $job : self::progress((array) $this->jobs->find($id), false);
            }
            if ($budget->exhausted()) {
                if (! $save($at)) {
                    return self::progress((array) $this->jobs->find($id), false);
                }
                $job = (array) $this->jobs->find($id);
                return self::progress($job, 'running' === $job['status']);
            }
        }
        $save($at);
        $error = MinRecords::check($at['records'], $min) ?? ['code' => MinRecords::CODE, 'message' => ''];

        return $this->fail($job, $holder, $error['code'], $error['message']);
    }

    /**
     * The missing phase's step (parity slice 8, spec M11-M16), within the budget left; completes the job once done.
     *
     * @param array<string, mixed> $job
     * @param array<string, int>   $counters
     */
    private function missingStep(
        array $job,
        Template $template,
        string $holder,
        ImportBudget $budget,
        array $counters
    ): JobProgress {
        $id = (int) $job['id'];
        $this->missing ??= new Missing($GLOBALS['wpdb'], $this->records, $this->journal, $this->planner);
        $stats = $job['stats'];
        $save = function (array $m, array $counters) use ($id, $holder, $stats): bool {
            return $this->jobs->update($id, [
                'counters' => $counters,
                'stats' => ['missing' => $m] + $stats,
            ], $holder, ['running']);
        };
        $result = $this->missing->run($job, $template, $job['stats']['missing'], $counters, $budget, $save);
        if ($result['stopped'] || ! $result['done']) {
            $now = (array) $this->jobs->find($id);
            if ($result['stopped'] && in_array($now['status'], ['cancelled', 'failed'], true)) {
                // Cancelled while this step held it (fix round 1, I2): it settles what it began, under its lease.
                $this->settleHeld($now, $holder);
                $now = (array) $this->jobs->find($id);
            }
            return self::progress($now, ! $result['stopped'] && 'running' === $now['status']);
        }

        return $this->afterMissing($job, $template, $holder, $budget, $result['counters'], $result['m']);
    }

    /**
     * Settles a stopped import's missing phase (EmDash's `settleStopped`, fix round 1, I2): what a step that died in
     * the act stage began is counted and finished, so a removal that landed carries its mark, its journal's written
     * state and its hook. Run when the import is cancelled and before it is rolled back. A step that holds the job
     * settles it itself when it finds the job cancelled.
     */
    public function settle(int $jobId): void
    {
        $job = $this->jobs->find($jobId);
        $settles = null !== $job && (Missing::settles($job) || ChildMissing::settles($job));
        if (null === $job || ! $settles || in_array($job['status'], ['created', 'running'], true)) {
            return;
        }
        $holder = bin2hex(random_bytes(8));
        $now = (int) floor(($this->clock)());
        if (! $this->jobs->acquireLease($jobId, $holder, $now + self::LEASE_GRACE_SECONDS, $now)) {
            return;
        }
        try {
            $this->settleHeld((array) $this->jobs->find($jobId), $holder);
        } finally {
            $this->jobs->releaseLease($jobId, $holder);
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function settleHeld(array $job, string $holder): void
    {
        $missing = Missing::settles($job);
        $children = ChildMissing::settles($job);
        if (! $missing && ! $children) {
            return;
        }
        try {
            $template = Template::fromValidated(self::object(JsonValue::decodeTemplate((string) $job['template'])));
        } catch (Throwable) {
            return;
        }
        $this->missing ??= new Missing($GLOBALS['wpdb'], $this->records, $this->journal, $this->planner);
        $counters = $job['counters'];
        $stats = $job['stats'];
        $moved = false;
        if ($missing) {
            [$m, $counters, $moved] = $this->missing->settle($job, $template, $stats['missing'], $counters);
            $stats = ['missing' => $m] + $stats;
        }
        if ($children) {
            // Parity slice 15: the child step's act stage settles the same way.
            $step = new ChildMissing($this->records, $this->missing);
            [$c, $counters, $stepMoved] = $step->settle($job, $template, $stats['childMissing'], $counters);
            $stats = ['childMissing' => $c] + $stats;
            $moved = $moved || $stepMoved;
        }
        if ($moved) {
            $this->jobs->update((int) $job['id'], [
                'counters' => $counters,
                'stats' => $stats,
            ], $holder, [(string) $job['status']]);
        }
    }

    /**
     * Completes the import with its counters and, when it had one, its missing phase's state and warning.
     *
     * @param array<string, mixed>      $job
     * @param array<string, int>        $counters
     * @param array<string, mixed>|null $missing
     */
    private function complete(array $job, string $holder, array $counters, ?array $missing): JobProgress
    {
        $id = (int) $job['id'];
        $patch = ['status' => 'completed', 'finished_at' => gmdate('Y-m-d H:i:s'), 'counters' => $counters];
        if (null !== $missing) {
            $patch['stats'] = ['missing' => $missing] + $job['stats'];
            if (is_string($missing['warning'] ?? null)) {
                $patch['warnings'] = array_merge((array) $job['warnings'], [$missing['warning']]);
            }
        }
        $done = $this->jobs->update($id, $patch, $holder, ['running']);
        if ($done) {
            // Announced from the run this step ended, not from a re-read a Resume may already have changed.
            $this->finished(['counters' => $counters] + $patch + $job);
        }

        return self::progress((array) $this->jobs->find($id), false);
    }

    /**
     * The job option `missing` (spec M7) checked against the template, and the limit it gives the job: null when the
     * template has no `rules.missing`.
     *
     * @param  array<string, mixed> $options
     * @return array{maxPercent: int}|false|null
     * @throws JobException `invalid_options`.
     */
    private static function missingLimit(Template $template, array $options): array|false|null
    {
        $rule = $template->rules()['missing'] ?? null;
        $option = $options['missing'] ?? null;
        if (null === $option) {
            return Rules::missingLimit(is_array($rule) ? $rule : null, null);
        }
        if (! is_array($rule)) {
            throw new JobException(
                'invalid_options',
                'missing applies only to a template that removes missing entries (rules.missing)',
                400,
            );
        }
        $valid = false === $option || (is_array($option) && array_keys($option) === ['maxPercent']
            && is_int($option['maxPercent']) && $option['maxPercent'] >= 0 && $option['maxPercent'] <= 100);
        if (! $valid) {
            throw new JobException('invalid_options', 'missing is false or { maxPercent } from 0 to 100', 400);
        }

        return Rules::missingLimit($rule, $option);
    }

    /**
     * One record (spec J8, J10): its row, and the counter it counts toward. It sets `zoneless` for the job warning
     * of template-format.md §11.1.
     *
     * @phpstan-impure
     * @param  array<string, mixed> $job
     * @throws MediaDeferred    When the step has no time left for a download (parity slice 9).
     * @throws MediaConfigError When the site can't store media.
     */
    private function record(
        array $job,
        Template $template,
        MapContext $ctx,
        int $seq,
        mixed $value,
        ?MediaImporter $media = null
    ): ?string {
        $id = (int) $job['id'];
        $prior = $this->records->find($id, $seq);
        if (null !== $prior && RecordRow::WRITING !== $prior->status) {
            // Finished before a step was killed, its counter not saved yet.
            return $prior->counter();
        }
        try {
            return $this->decide($job, $template, $ctx, $seq, $value, $prior, $media);
        } catch (MediaDeferred | MediaConfigError $e) {
            throw $e;
        } catch (Throwable $e) {
            $error = ['code' => 'internal', 'message' => $e->getMessage()];
            $failed = new RecordRow(RecordRow::FAILED, $prior?->sourceKey, $prior?->entityId, $prior?->action, [], [
                $error,
            ]);
            $failed->childMap = $this->childOf['map'] ?? null;
            $failed->parentKey = $this->childOf['parentKey'] ?? null;
            $this->records->put($id, $seq, $failed);
            return (string) $failed->counter();
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function decide(
        array $job,
        Template $template,
        MapContext $ctx,
        int $seq,
        mixed $value,
        ?RecordRow $prior,
        ?MediaImporter $media = null
    ): string {
        $id = (int) $job['id'];
        if ($value instanceof ReaderError) {
            return $this->saved($id, $seq, new RecordRow(RecordRow::FAILED, null, null, null, [], [
                ['code' => $value->code, 'message' => $value->message],
            ]), 'failed');
        }
        $child = $this->childOf;
        $this->parentMaps = null;
        $bindings = null === $child ? null : ['parent' => $child['parentValue']];
        $mapped = $this->engine->map($template, $value, $ctx, $bindings);
        // §11.1: the job is told when a date read named no timezone, whether or not the record writes it.
        $this->zoneless = $mapped->publishedAtNoTimezone;
        if ($mapped->filtered) {
            return $this->saved($id, $seq, new RecordRow(RecordRow::FILTERED), 'filtered');
        }
        $entity = $template->entity() ?? 'post';
        $owner = $template->owner();
        // Template-format.md §13.1: the children are read, and their count checked, before anything is written. A
        // record's `too_many_children` names no field.
        $childrenError = null;
        if (! $mapped->failed() && null === $child && [] !== $template->children()) {
            $read = $this->engine->children($template, $value);
            if (! $read['ok'] && isset($read['error'])) {
                $childrenError = $read['error'];
            } else {
                $this->parentMaps = $this->engine->mapsRead($template, $read['lists'], $value);
            }
        }
        if (null === $childrenError && ! $mapped->failed() && null !== $child && null !== $mapped->key) {
            if ($this->records->childKeyTaken($id, $child['map'], $mapped->key, $seq)) {
                $mapped->addError('key', 'child_key_repeated', sprintf(
                    'Another child in this import has the key "%s"; make child keys unique, for example with $parent',
                    $mapped->key,
                ));
            }
        }
        $mapFailed = null !== $childrenError || $mapped->failed();
        if (! $mapFailed) {
            // Parity slice 11 (spec D11): references, authors, parents and roles, looked up before anything is planned.
            $map = $template->childMap();
            $planned = $job['dryRun']
                ? fn (string $key): bool => $this->records->plannedCreate($id, $seq, $key, $map)
                : null;
            $this->links->resolve($template, $mapped, $planned);
        }
        if (! $mapped->failed() && null !== $child) {
            // §13.2: the parent link holds the parent post's ID; a dry run's planned parent, which has none, its key.
            $mapped->fields[(string) $template->parentField()] = $child['parentId'] ?? $child['parentKey'];
        }
        // Parity slice 9 (spec I12): the record's media, looked up without the network.
        $files = $mapFailed || $mapped->failed() ? null : RecordMedia::of($template, $mapped);
        if (null !== $files) {
            if (null === $media) {
                $mapped->addError('media', 'media_config', 'This site can\'t import media from URLs');
            } else {
                $media->at($seq);
                $files->lookup($media, (bool) $job['dryRun']);
            }
        }
        // Parity slice 10 (spec B10): the block layout, filled with lookups only for the provisional plan.
        $layout = $mapFailed || $mapped->failed() ? null : $this->layout($job, $template, $mapped);
        $fill = null;
        if (null !== $layout) {
            $media?->at($seq);
            $fill = $this->filler->fill($layout, $value, $template->format(), new FillContext(0, $media, true));
            self::filled($mapped, $fill);
        }
        $unmapped = function () use ($job, $template, $mapped, $entity, $owner, $id, $seq, $childrenError): string {
            $found = null === $mapped->key ? null : $this->writer->find($template, $mapped->key);
            if (! $job['dryRun'] && null !== $found) {
                // A record of another owner takes the stamp away whatever its outcome (parity slice 8, spec M5).
                Owner::drop($entity, $found, $owner);
            }
            // The row names the entity it reached, so the missing phase knows the feed has it (fix round 1, I3).
            return $this->saved($id, $seq, new RecordRow(
                RecordRow::FAILED,
                $mapped->key,
                $found,
                null,
                [],
                null === $childrenError ? $mapped->errors : [...$mapped->errors, $childrenError],
                $mapped->warnings,
            ), 'failed');
        };
        if (null !== $childrenError || $mapped->failed()) {
            return $unmapped();
        }
        $parents = $this->plannedParents($job, $template, $seq);
        $plan = $this->planner->decide($template, $mapped, $prior, (bool) $job['publish'], $parents);
        $moved = null === $child ? null : $this->moved($child, $plan['entityId']);
        // Task 24d (EmDash's `isLocked`, `engine/batch.ts`): checked before any download, so a locked post costs none.
        $locked = $this->locked($job, $entity, $owner, $mapped, $plan, $seq);
        if (null !== $locked) {
            return $locked;
        }
        if (! $job['dryRun'] && null !== $media && in_array($plan['action'], ['create', 'update'], true)) {
            // The provisional plan writes: download what waits, then plan again with the attachments (EmDash's
            // order). A dry run never downloads.
            $parent = 'post' === $entity ? (int) ($plan['entityId'] ?? 0) : 0;
            $again = false;
            if (null !== $files && $files->waiting()) {
                if (! $files->obtain($media, $parent)) {
                    return $unmapped();
                }
                $again = true;
            }
            if (null !== $layout && null !== $fill && [] !== $fill->pending) {
                $context = new FillContext($parent, $media, false);
                $fill = $this->filler->fill($layout, $value, $template->format(), $context);
                self::filled($mapped, $fill);
                if (null !== $fill->error) {
                    return $unmapped();
                }
                $again = true;
            }
            if ($again) {
                $plan = $this->planner->decide($template, $mapped, $prior, (bool) $job['publish'], $parents);
                // Task 24d fix round 1: and again on the plan the run writes, as EmDash's write refuses a locked entry
                // (`engine/batch.ts`). A download takes time, in which someone may open the post, and a create may
                // have become an update of a post written meanwhile.
                $locked = $this->locked($job, $entity, $owner, $mapped, $plan, $seq);
                if (null !== $locked) {
                    return $locked;
                }
            }
        }
        $warnings = array_merge($mapped->warnings, $plan['warnings']);
        if (null !== $moved && in_array($plan['action'], ['create', 'update'], true)) {
            // §13.1: a write that links the child to another parent than before.
            $warnings[] = $moved;
        }
        $written = null !== $plan['entityId'] && 'conflict' !== $plan['action']
            && ('unchanged' !== $plan['action'] || $plan['refresh']);
        if (! $job['dryRun'] && null !== $plan['entityId'] && ! $written) {
            Owner::drop($entity, $plan['entityId'], $owner);
        }
        if ('conflict' === $plan['action']) {
            // Its post is in the Trash, moved there by the missing phase (spec M18).
            return $this->saved($id, $seq, new RecordRow(
                RecordRow::CONFLICT,
                $mapped->key,
                $plan['entityId'],
                null,
                [],
                $plan['errors'],
                $warnings,
            ), 'conflict');
        }
        if ('failed' === $plan['action']) {
            return $this->saved($id, $seq, new RecordRow(
                RecordRow::FAILED,
                $mapped->key,
                $plan['entityId'],
                null,
                [],
                $plan['errors'],
                $warnings,
            ), 'failed');
        }
        if ($job['dryRun']) {
            return $this->saved($id, $seq, new RecordRow(
                RecordRow::PLANNED,
                $mapped->key,
                $plan['entityId'],
                $plan['action'],
                $plan['changes'],
                [],
                $warnings,
            ), (string) (new RecordRow(RecordRow::PLANNED, null, null, $plan['action']))->counter());
        }

        $repairing = null !== $prior && RecordRow::WRITING === $prior->status;
        $journaled = true === ($job['stats']['journal'] ?? false);
        $key = (string) $mapped->key;
        $action = $repairing ? (string) $prior->action : $plan['action'];
        if ('unchanged' === $plan['action'] && ! $repairing) {
            if ($plan['refresh'] && null !== $plan['entityId']) {
                update_metadata($entity, $plan['entityId'], Fingerprints::META_KEY, $plan['fingerprints']);
                $this->stamp($job, $template, $plan['entityId'], $plan['refreshed'], false, $plan['unconfirmed']);
                Owner::drop($entity, $plan['entityId'], $owner);
            }
            return $this->saved($id, $seq, new RecordRow(
                RecordRow::UNCHANGED,
                $mapped->key,
                $plan['entityId'],
                'unchanged',
                [],
                [],
                $warnings,
            ), 'unchanged');
        }
        $changes = $repairing ? $prior->changes : $plan['changes'];
        $entityId = $plan['entityId'];
        if ($repairing && 'unchanged' === $plan['action'] && $plan['refresh'] && null !== $entityId) {
            // The write landed and its fingerprints didn't: keep them now.
            update_metadata($entity, $entityId, Fingerprints::META_KEY, $plan['fingerprints']);
        }
        if ('unchanged' !== $plan['action'] || null === $entityId || $plan['adopted']) {
            // Not written yet, or not wholly (an adopted entity lacks its key): mark it, then write it.
            $marked = new RecordRow(RecordRow::WRITING, $mapped->key, $entityId, $action, $changes, [], $warnings);
            if (null === $entityId) {
                // Where this create begins: a repair adopts only a user or term made after it. A repair that gets here
                // found no match, so it takes its own (Ruling 29).
                $marked->writeAfter = $this->writer->watermark($template);
            }
            // Write-ahead (parity slice 7, spec R3): what the entity holds before the job's first write to it.
            $parentKey = $child['parentKey'] ?? null;
            $refused = $journaled
                ? $this->journal->begin($id, $seq, $template, $key, $entityId, Journal::UPDATE, $parentKey)
                : null;
            if (null !== $refused) {
                return $this->saved($id, $seq, new RecordRow(
                    RecordRow::FAILED,
                    $mapped->key,
                    $entityId,
                    $action,
                    [],
                    [$refused],
                    $warnings,
                ), 'failed');
            }
            if (RecordRow::FAILED === $this->saved($id, $seq, $marked, RecordRow::WRITING)) {
                return RecordRow::FAILED;
            }
            // An update sends only what changed (Ruling 28); a create, or an adopted entity, gets everything.
            $only = null === $entityId || $plan['adopted'] ? null : array_column($plan['changes'], 'field');
            $result = $this->writer->write($template, $mapped, $entityId, $ctx, $plan['fingerprints'], $only);
            if ('failed' === $result->status || null === $result->postId) {
                return $this->saved($id, $seq, new RecordRow(RecordRow::FAILED, $mapped->key, $entityId, $action, [], [
                    self::error((string) $result->error),
                ], $warnings), 'failed');
            }
            $entityId = $result->postId;
            foreach ($result->warnings as $warning) {
                $warnings[] = self::error($warning);
            }
            if (null !== $files && null !== $media) {
                if ('post' === $entity) {
                    // A create's media was stored before its post existed.
                    $files->attachTo($media, $entityId);
                }
                $files->usedBy($media);
            }
            if (null !== $fill && null !== $media) {
                foreach ($fill->attachments as $attachment) {
                    $media->attach($attachment, $entityId);
                    $media->used($attachment);
                }
            }
        }
        if ($plan['republish']) {
            wp_publish_post($entityId);
        }
        $created = 'create' === $action;
        $names = $created || $plan['adopted']
            ? $plan['names']
            // The names that still held their written state are kept again too: what this write did to them is its own
            // (WordPress making a published slug unique, say), not an editor's.
            : array_merge(
                array_intersect($plan['names'], array_column($changes, 'field')),
                $plan['refreshed'],
                $plan['held'],
            );
        $this->stamp($job, $template, $entityId, $names, $created, $plan['unconfirmed']);
        Owner::drop($entity, $entityId, $owner);
        if ($journaled) {
            $this->journal->wrote($id, $template, $key, $entityId);
        }
        $failed = Hooks::recordWritten($entityId, [
            'entity' => $entity,
            'action' => 'create' === $action ? 'create' : 'update',
            'job_id' => $id,
            'template_id' => (string) $job['templateId'],
            'schedule_id' => $job['scheduleId'],
            'owner' => (string) ($template->owner() ?? ''),
            'key' => $mapped->key,
            'changes' => $changes,
        ] + (null === $child ? [] : ['parent_id' => (int) $child['parentId']]));
        if (null !== $failed) {
            $warnings[] = $failed;
        }
        $status = 'create' === $action ? RecordRow::CREATED : RecordRow::UPDATED;
        return $this->saved($id, $seq, new RecordRow(
            $status,
            $mapped->key,
            $entityId,
            $action,
            $changes,
            [],
            $warnings,
        ), $status);
    }

    /**
     * The parents earlier records of a dry run plan to write, by entity (Ruling 60, I-N1), so its loop check reads the
     * hierarchy the real run will have reached at this record. Empty for a real run, which has written them, and for a
     * template that maps no parent. Kept for the step and topped up from the job's rows, so a dry run split over many
     * steps (or requests) reads them all.
     *
     * @param  array<string, mixed> $job
     * @return array<int, int>
     */
    private function plannedParents(array $job, Template $template, int $seq): array
    {
        $field = match ($template->entity()) {
            'post' => 'post_parent',
            'term' => 'parent',
            default => null,
        };
        if (! $job['dryRun'] || null === $field || ! array_key_exists($field, $template->fields())) {
            return [];
        }
        if (null !== $template->childMap()) {
            // A child's parent field links it to its parent record's post, which is no hierarchy of its own type.
            return [];
        }
        $id = (int) $job['id'];
        $overlay = $this->plannedParents;
        if (null === $overlay || $id !== $overlay['job'] || $overlay['through'] > $seq) {
            $overlay = ['job' => $id, 'through' => 0, 'parents' => []];
        }
        foreach ($this->records->parentChanges($id, $overlay['through'], $seq, $field) as [$entity, $parent]) {
            $overlay['parents'][$entity] = $parent;
        }
        $overlay['through'] = $seq;
        $this->plannedParents = $overlay;

        return $overlay['parents'];
    }

    /**
     * Keeps the job, the written state of `$names` (spec M3), `$unconfirmed` marked (`Owner::UNCONFIRMED`) and, for a
     * create from a saved source, that source on the entity; any missing mark goes. `flux_importer/record_written`
     * fires after this, so a listener that saves the post moves its modified time past the written one: the next
     * run reads it as saved by someone (names the import hasn't written count as edited), and a mapped value it
     * changes as an editor's change.
     *
     * @param array<string, mixed> $job
     * @param list<string>         $names
     * @param list<string>         $unconfirmed
     */
    private function stamp(
        array $job,
        Template $template,
        int $entityId,
        array $names,
        bool $created,
        array $unconfirmed = []
    ): void {
        $entity = $template->entity() ?? 'post';
        $base = $created ? null : Owner::written($entity, $entityId);
        $child = $this->childOf;
        Owner::stamp(
            $entity,
            $entityId,
            (int) $job['id'],
            $this->planner->writtenState(
                $template,
                $entityId,
                array_values(array_unique($names)),
                $base,
                $unconfirmed,
            ),
            $created && JobSource::SOURCE === $job['sourceKind'] ? (string) $job['sourceRef'] : null,
            null === $child || null === $child['parentId']
                ? null
                : Owner::parentLink($child['map'], $child['parentId']),
        );
    }

    /**
     * The warning `child_moved` (template-format.md §13.1) when the child's post is linked, through its map, to
     * another parent than the one it is written under now, else null.
     *
     * @param array{map: string, parentValue: mixed, parentKey: string, parentId: ?int, parentSeq: int} $child
     * @return array{code: string, message: string}|null
     */
    private function moved(array $child, ?int $entityId): ?array
    {
        $was = null === $entityId ? null : Owner::linkedParent($entityId, $child['map']);
        if (null === $was || $was === $child['parentId']) {
            return null;
        }
        $from = (string) get_post_meta($was, \FluxImporter\Storage\Database\Migrator::META_KEY, true);
        if ($from === $child['parentKey']) {
            return null;
        }

        return [
            'code' => 'child_moved',
            'message' => sprintf(
                'Moved from parent %s to %s',
                '' === $from ? (string) $was : $from,
                $child['parentKey'],
            ),
        ];
    }

    /**
     * A rollback's step under the lease (spec R9): the import's journal rows newest first, then its attachments, one
     * row at a time within the budget, saving the cursor (the last journal row done), the counters and the `undo`
     * split after every row.
     *
     * @param array<string, mixed> $job
     */
    private function rollback(array $job, Template $template, string $holder, float $seconds, int $stopAt): JobProgress
    {
        $id = (int) $job['id'];
        $importId = (int) $job['sourceRef'];
        $import = $this->jobs->find($importId);
        if (null === $import || true === ($import['stats']['purging'] ?? false)) {
            return $this->fail($job, $holder, 'rollback_original_gone', sprintf(
                'Import %d, which this rollback undoes, is past the retention period and was deleted',
                $importId,
            ));
        }
        if (! $job['dryRun'] && (int) ($import['stats']['rolledBackBy'] ?? 0) !== $id) {
            // Its mark was never saved (the request died after the insert) or names another rollback.
            return $this->fail($job, $holder, 'rollback_not_marked', sprintf(
                'Import %d isn\'t marked as rolled back by this rollback, so it changes nothing; roll the import back '
                . 'again',
                $importId,
            ));
        }
        $budget = $this->budget($seconds, $stopAt);
        $counters = $job['counters'];
        $stats = $job['stats'];
        $undo = ['deleted' => 0, 'restored' => 0, 'recovered' => 0];
        $undo = array_map('intval', (is_array($stats['undo'] ?? null) ? $stats['undo'] : []) + $undo);
        $phase = 'media' === ($stats['phase'] ?? null) ? 'media' : 'entities';
        $cursor = (int) $job['cursor']['offset'];
        $done = (int) $job['cursor']['seq'];
        while (true) {
            $rows = $this->journal->next($importId, 'media' === $phase, $cursor, 20);
            if ([] === $rows && 'entities' === $phase) {
                $phase = 'media';
                $cursor = 0;
                continue;
            }
            if ([] === $rows) {
                break;
            }
            foreach ($rows as $row) {
                $result = $this->revertRow($job, $template, $row);
                $counter = $result->counter();
                if (null !== $counter) {
                    $counters[$counter] = ($counters[$counter] ?? 0) + 1;
                }
                if ('reverted' === $counter && isset(RecordRow::UNDO[(string) $result->action])) {
                    ++$undo[RecordRow::UNDO[(string) $result->action]];
                }
                $cursor = $row['id'];
                $saved = $this->jobs->update($id, [
                    'cursor_offset' => $cursor,
                    'cursor_seq' => ++$done,
                    'counters' => $counters,
                    'stats' => ['undo' => $undo, 'phase' => $phase] + $stats,
                ], $holder, ['running']);
                if (! $saved) {
                    return self::progress((array) $this->jobs->find($id), false);
                }
                if (0 === ($done % 10) && wp_cache_supports('flush_runtime')) {
                    wp_cache_flush_runtime();
                }
                if ($budget->exhausted()) {
                    $job = (array) $this->jobs->find($id);
                    return self::progress($job, 'running' === $job['status']);
                }
            }
        }

        $patch = ['status' => 'completed', 'finished_at' => gmdate('Y-m-d H:i:s')];
        if ($this->jobs->update($id, $patch, $holder, ['running'])) {
            $stats = ['undo' => $undo, 'phase' => $phase] + $stats;
            $this->finished(['counters' => $counters, 'stats' => $stats] + $patch + $job);
        }

        return self::progress((array) $this->jobs->find($id), false);
    }

    /**
     * One journal row of a rollback: its row as a killed step left it, or reverted (or planned) now. A row that throws
     * fails, and its entity is kept.
     *
     * @param array<string, mixed> $job
     * @param Row                  $row
     */
    private function revertRow(array $job, Template $template, array $row): RecordRow
    {
        $id = (int) $job['id'];
        $seq = $row['id'];
        $prior = $this->records->find($id, $seq);
        if (null !== $prior && RecordRow::WRITING !== $prior->status) {
            // Finished before a step was killed, its counter not saved yet.
            return $prior;
        }
        $mark = function (RecordRow $writing) use ($id, $seq): bool {
            if (! $this->records->put($id, $seq, $writing)) {
                throw new RuntimeException('The row could not be saved: ' . $this->records->lastError());
            }
            return true;
        };
        // Parity slice 15: a child's row is undone with its map's template (template-format.md §13.5).
        $own = null !== $row['childMap'] && isset($template->children()[$row['childMap']])
            ? $template->child($row['childMap'])
            : $template;
        try {
            $result = $this->revert->row($row, $job, $own, $prior, $mark);
        } catch (Throwable $e) {
            $result = new RecordRow(RecordRow::FAILED, $row['sourceKey'], $row['objectId'], $prior?->action, [], [
                ['code' => 'internal', 'message' => $e->getMessage()],
            ]);
        }
        $result->seq = $seq;
        $result->childMap = $row['childMap'];
        $result->parentKey = $row['parentKey'];
        $counter = (string) $result->counter();
        if (RecordRow::FAILED === $this->saved($id, $seq, $result, $counter) && RecordRow::FAILED !== $counter) {
            // The row was refused: it counts as failed, as `saved()` wrote it.
            return new RecordRow(RecordRow::FAILED, $result->sourceKey, $result->entityId, $result->action);
        }

        return $result;
    }

    /**
     * The `locked` row's counter when the plan would update a post someone else has open in the editor, after saving
     * that row; null when it wouldn't (Task 24d). The dry run says the same, so its plan matches what the run will do;
     * a real run takes the stamp of another owner away, as for any record it doesn't write.
     *
     * @param array<string, mixed> $job
     * @param Decision             $plan
     */
    private function locked(
        array $job,
        string $entity,
        ?string $owner,
        MappedRecord $mapped,
        array $plan,
        int $seq
    ): ?string {
        $post = $plan['entityId'];
        if ('post' !== $entity || 'update' !== $plan['action'] || null === $post || 0 === EditLock::holder($post)) {
            return null;
        }
        if (! $job['dryRun']) {
            Owner::drop($entity, $post, $owner);
        }

        return $this->saved((int) $job['id'], $seq, new RecordRow(
            RecordRow::LOCKED,
            $mapped->key,
            $post,
            $plan['action'],
            [],
            [['code' => 'locked', 'message' => self::LOCKED_MESSAGE]],
            array_merge($mapped->warnings, $plan['warnings']),
        ), 'locked');
    }

    /**
     * Writes the record's row and returns `$counter`; when the database refuses the row, the record fails with
     * `record_not_saved` instead, so the counters never count a record its row doesn't show.
     */
    private function saved(int $id, int $seq, RecordRow $row, string $counter): string
    {
        if (null !== $this->childOf) {
            // Template-format.md §13.3: a child's row names its map and its parent's key.
            $row->childMap = $this->childOf['map'];
            $row->parentKey = $this->childOf['parentKey'];
        } elseif (null !== $this->parentMaps && self::parentWrote($row)) {
            // §13.4 "Which parents": a parent that wrote or matched its entry keeps the maps it read.
            $row->children = $this->parentMaps;
        }
        if ($this->records->put($id, $seq, $row)) {
            return $counter;
        }
        $error = ['code' => 'record_not_saved', 'message' => 'The record\'s row could not be saved: '
            . $this->records->lastError()];
        $failed = new RecordRow(RecordRow::FAILED, $row->sourceKey, $row->entityId, $row->action, [], [$error]);
        $failed->warnings = $row->warnings;
        $failed->childMap = $row->childMap;
        $failed->parentKey = $row->parentKey;
        $this->records->put($id, $seq, $failed);

        return RecordRow::FAILED;
    }

    /**
     * Ends the job `failed` with the error, while the step still holds it.
     *
     * @param array<string, mixed> $job
     */
    private function fail(array $job, string $holder, string $code, string $message): JobProgress
    {
        $id = (int) $job['id'];
        $patch = [
            'status' => 'failed',
            'error' => ['code' => $code, 'message' => $message],
            'counters' => $job['counters'],
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ];
        $done = $this->jobs->update($id, $patch, $holder, ['running']);
        if ($done) {
            // Announced from the run this step ended: a Resume that lands before the re-read below starts the next
            // run, whose end is announced in its turn (Ruling 28).
            $this->finished($patch + $job);
        }

        return self::progress((array) $this->jobs->find($id), false);
    }

    /**
     * What a real job's run announces when it ends (spec J13, Ruling 27): once for each run, however often the same
     * run is finalised. A failed job that is resumed starts a new run, whose end is announced again; cancelling a
     * failed job ends no run (`$runEnded` false). A completed or cancelled job lets go of the files only it read; a
     * failed one keeps them for Resume.
     *
     * @param array<string, mixed> $job
     */
    private function finished(array $job, bool $runEnded = true): void
    {
        if ($job['dryRun']) {
            return;
        }
        if ($runEnded && $this->jobs->announce((int) $job['id'], self::runOf($job))) {
            Hooks::jobFinished((int) $job['id'], [
                'status' => (string) $job['status'],
                'counters' => $job['counters'],
                'template_id' => (string) $job['templateId'],
                'schedule_id' => $job['scheduleId'],
                'origin' => (string) $job['origin'],
                'kind' => (string) $job['kind'],
            ]);
        }
        if (in_array($job['status'], ['completed', 'cancelled'], true)) {
            $this->release($job);
        }
    }

    /**
     * The job's run: 0 for its first, one more for each Resume.
     *
     * @param array<string, mixed> $job
     */
    private static function runOf(array $job): int
    {
        return (int) ($job['stats']['run'] ?? 0);
    }

    /**
     * Lets go of the files only the job reads, as it is deleted (retention, parity slice 7 spec R13).
     *
     * @param array<string, mixed> $job
     */
    public function forget(array $job): void
    {
        $this->release($job);
    }

    /**
     * The carried failures as stored, kept only where well formed.
     *
     * @param  array<mixed> $failed
     * @return array<string, array{code: string, message: string}>
     */
    private static function failures(array $failed): array
    {
        $out = [];
        foreach ($failed as $url => $issue) {
            if (is_array($issue) && is_string($issue['code'] ?? null) && is_string($issue['message'] ?? null)) {
                $out[(string) $url] = ['code' => $issue['code'], 'message' => $issue['message']];
            }
        }

        return $out;
    }

    /**
     * Deletes a converted file no other job reads; a fetched file goes once neither a source nor another job names it.
     *
     * @param array<string, mixed> $job
     */
    private function release(array $job): void
    {
        $stagedId = $job['stagedId'] ?? null;
        if (! is_string($stagedId) || $this->jobs->usesStaged($stagedId, (int) $job['id'])) {
            return;
        }
        if ($job['converted'] || ! $this->sources->usesStaged($stagedId)) {
            $this->staged->delete($stagedId);
        }
    }

    /**
     * The file the job reads, or null when it is gone.
     *
     * @param array<string, mixed> $job
     */
    private function path(array $job): ?string
    {
        if (is_string($job['stagedId'] ?? null)) {
            return $this->staged->path($job['stagedId']);
        }
        $path = $job['path'] ?? null;

        return is_string($path) && is_file($path) && is_readable($path) ? $path : null;
    }

    /**
     * Refuses a job whose missing-entries phase would run on part of a paged feed (`template-format.md` §10, EmDash
     * Ruling 34 I6, `partialFeed`): the template pages, and the saved URL source's last fetch was made without that
     * paging (page 1 only, or other paging). Every entry on the other pages would read as missing. Called only when
     * the job runs the phase; a dry run is refused too, as its real run imports the dry run's file. `$row` is the
     * source row `resolve()` read the file from, so the check is of the very fetch the job reads (review M2).
     *
     * @param  array<string, mixed>|null $row
     * @throws JobException `partial_feed` (409).
     */
    private function refusePartialFeed(mixed $template, ?array $row): void
    {
        if (null === $row || ! is_array($template)) {
            return;
        }
        $paged = Paging::of($template['source'] ?? null);
        // A provider's source never pages, so its fetch has no paging to compare (EmDash Ruling 35).
        if (null === $paged || UrlProvider::KIND !== $row['kind']) {
            return;
        }
        $fetch = $row['lastFetch'];
        if (! $fetch instanceof LastFetch || $fetch->paged === Paging::key($paged)) {
            return;
        }
        throw new JobException('partial_feed', sprintf(
            'The last fetch of the source "%s" %s, so rules.missing would treat the entries it lacks as missing. '
            . 'Fetch the source again with the template\'s source block, or run without the missing-entries phase',
            (string) $row['name'],
            null === $fetch->paged
                ? 'is its page 1 only'
                : 'was made with another format, records path or paging than the template\'s',
        ), 409);
    }

    /**
     * The file a source names, its staged id and hash, its CSV delimiter, and the saved source's row (null for an
     * upload or a file).
     *
     * With `$reuseStaged` (WordPress Task 30), a source without a staged file is refused as EmDash refuses a re-run.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: array<string, mixed>|null}
     * @throws JobException When it names nothing readable.
     */
    private function resolve(JobSource $source, bool $reuseStaged = false): array
    {
        switch ($source->kind) {
            case JobSource::SOURCE:
                $row = $this->sources->find($source->id);
                if (null === $row) {
                    throw new JobException('source_not_found', 'sourceId names no source', 404);
                }
                $fetch = $row['lastFetch'];
                $path = $fetch instanceof LastFetch ? $this->staged->path($fetch->stagedId) : null;
                if ((! $fetch instanceof LastFetch || null === $path) && $reuseStaged) {
                    throw new JobException('no_staged_file', sprintf(
                        'The source "%s" has no staged file to run again; fetch it first',
                        (string) $row['name'],
                    ), 409);
                }
                if (! $fetch instanceof LastFetch || null === $path) {
                    throw new JobException('not_fetched', 'The source has no fetched file; fetch it first', 409);
                }
                $delimiter = is_string($row['delimiter']) ? $row['delimiter'] : null;
                return [$path, $fetch->stagedId, $fetch->sha256, $delimiter, $row];
            case JobSource::UPLOAD:
                $file = $this->files->find((int) $source->id);
                if (null === $file || ! is_file((string) $file['path'])) {
                    throw new JobException('file_not_found', 'fileId names no uploaded file', 404);
                }
                return [(string) $file['path'], null, null, null, null];
            case JobSource::FILE:
                if (! is_file($source->id) || ! is_readable($source->id)) {
                    throw new JobException('file_not_found', 'The file could not be read', 404);
                }
                return [$source->id, null, null, null, null];
            case JobSource::TEXT:
                // Parity slice 14 (spec D7): an agent's text, staged; the job keeps its staged id, never its path.
                $path = $this->staged->path($source->id);
                if (null === $path) {
                    throw new JobException('file_not_found', 'The text to plan from is no longer stored', 404);
                }
                return [$path, $source->id, (string) hash_file('sha256', $path), null, null];
            default:
                throw new JobException('invalid_options', 'A job reads an upload or a source', 400);
        }
    }

    /**
     * Converts the workbook into a staged JSON Lines file (spec J6).
     *
     * @return array{0: string, 1: list<string>, 2: int, 3: int} The staged id, the conversion's warnings, its row
     *         count and the rows it skipped.
     * @throws JobException When the workbook can't be converted.
     */
    private function convert(?string $path, Template $template): array
    {
        $reader = new XlsxReader();
        try {
            $part = $this->staged->partPath($this->staged->newPartName());
        } catch (RuntimeException $e) {
            throw new JobException('source_error', $e->getMessage(), 500);
        }
        $error = $reader->convert((string) $path, $template->source(), $part);
        if (null !== $error) {
            wp_delete_file($part);
            self::refuse($error);
        }
        try {
            $stagedId = $this->staged->stage($part);
        } catch (RuntimeException $e) {
            wp_delete_file($part);
            throw new JobException('source_error', $e->getMessage(), 500);
        }

        return [$stagedId, $reader->warnings(), $reader->converted(), $reader->skipped()];
    }

    /**
     * Reads the source's first record, so a file that can't be read at all is refused now, as EmDash's `locate`
     * refuses it.
     *
     * @param array<string, mixed> $options
     * @throws JobException When the source can't be read.
     */
    private function checkSource(Template $template, string $path, array $options): void
    {
        try {
            $reader = $this->readers->for($template->format());
        } catch (InvalidArgumentException) {
            throw new JobException('unsupported_format', 'No reader for the format', 422);
        }
        foreach ($reader->records($path, $template->source(), $options) as $value) {
            if ($value instanceof ReaderError && $value->fatal) {
                self::refuse($value);
            }
            return;
        }
    }

    /**
     * @throws JobException Always.
     */
    private static function refuse(ReaderError $error): never
    {
        if ('too_large' === $error->code) {
            throw new JobException('too_large', $error->message, 413);
        }
        throw new JobException('source_error', $error->message, 422, ['code' => $error->code]);
    }

    /**
     * The template's block layout as the job keeps it (parity slice 10, spec B3): `{pattern, content}`, read once, or
     * null without a `blocks` mapping.
     *
     * @return array{pattern: string, content: string}|null
     * @throws JobException When the pattern no longer exists.
     */
    private static function layoutOf(Template $template): ?array
    {
        $mapping = $template->fields()['post_content'] ?? null;
        if (! is_array($mapping) || 'blocks' !== ($mapping['type'] ?? null)) {
            return null;
        }
        $layout = is_array($mapping['layout'] ?? null) ? $mapping['layout'] : [];
        $pattern = is_string($layout['pattern'] ?? null) ? $layout['pattern'] : '';
        try {
            $blocks = BlockLayout::load($pattern);
        } catch (InvalidArgumentException $e) {
            throw new JobException('template_not_runnable', 'The template can\'t run on this site', 422, [
                'problems' => self::problems([
                    new Problem('fields.post_content.layout.pattern', $e->getMessage(), 'layout_not_found'),
                ]),
            ]);
        }

        return ['pattern' => $pattern, 'content' => serialize_blocks($blocks)];
    }

    /**
     * The job's block layout, parsed once per job (spec B3), or null when the template has no `blocks` mapping. A job
     * that keeps none fails the record.
     *
     * @param  array<string, mixed> $job
     * @return list<array<string, mixed>>|null
     */
    private function layout(array $job, Template $template, MappedRecord $mapped): ?array
    {
        $mapping = $template->fields()['post_content'] ?? null;
        if (! is_array($mapping) || 'blocks' !== ($mapping['type'] ?? null)) {
            return null;
        }
        $id = (int) $job['id'];
        if (! isset($this->layouts[$id])) {
            $kept = $job['stats']['layout']['content'] ?? null;
            if (! is_string($kept)) {
                $mapped->addError('post_content', 'layout_not_found', 'The job keeps no block layout');
                return null;
            }
            $this->layouts = [$id => array_values(parse_blocks($kept))];
        }

        return $this->layouts[$id];
    }

    /**
     * A filled layout into the record (spec B10-B12): `post_content` holds the serialized blocks, and its warnings
     * replace those of an earlier fill of the same record.
     */
    private static function filled(MappedRecord $mapped, FillResult $fill): void
    {
        $mapped->warnings = array_values(array_filter(
            $mapped->warnings,
            static fn (array $w): bool => 'post_content' !== $w['field'],
        ));
        if (null !== $fill->error) {
            $mapped->addError('post_content', $fill->error['code'], $fill->error['message']);
            return;
        }
        $mapped->fields['post_content'] = serialize_blocks($fill->blocks);
        foreach ($fill->warnings as $warning) {
            $mapped->addWarning('post_content', $warning['code'], $warning['message']);
        }
    }

    /**
     * A template the caller holds, as a template row reads (a one-off run): no id, name or revision, never waiting to
     * be re-mapped, with no migration notes.
     *
     * @return array<string, mixed>
     */
    private static function oneOff(mixed $template): array
    {
        return [
            'id' => '',
            'name' => '',
            'revision' => 0,
            'template' => $template,
            'needs_remap' => false,
            'migration_notes' => null,
        ];
    }

    /**
     * @param  array<string, mixed> $row A template row.
     * @throws JobException When the template is invalid, doesn't fit this site, or waits for a remap or a rewrite.
     */
    private function runnable(array $row): Template
    {
        if (true === ($row['needs_remap'] ?? false)) {
            throw new JobException('template_needs_remap', self::needsRemapMessage((string) $row['name']), 409);
        }
        $problems = $this->validator->validate($row['template']);
        if ([] !== $problems) {
            throw new JobException('invalid_template', 'The template is invalid', 422, [
                'problems' => self::problems($problems),
            ]);
        }
        $template = Template::fromValidated(self::object($row['template']));
        $site = $this->validator->checkSite($template);
        if ([] !== $site) {
            throw new JobException('template_not_runnable', 'The template can\'t run on this site', 422, [
                'problems' => self::problems($site),
            ]);
        }
        $notes = $row['migration_notes'] ?? null;
        if (is_array($notes) && true === ($notes['filterRewriteNeeded'] ?? false)) {
            throw new JobException(
                'filter_rewrite_needed',
                'The importer this template came from had filter rules templates can\'t express; rewrite '
                . 'source.filter, then clear the migration note',
                409,
            );
        }

        return $template;
    }

    private static function context(Template $template, bool $publish): MapContext
    {
        $hierarchical = [];
        foreach (array_keys($template->taxonomies()) as $taxonomy) {
            $hierarchical[$taxonomy] = is_taxonomy_hierarchical((string) $taxonomy);
        }

        return new MapContext(
            (new WordPressSite())->timezone(),
            (int) floor(microtime(true) * 1000),
            $publish,
            $hierarchical,
        );
    }

    /**
     * @param array<string, mixed> $job
     */
    private static function progress(array $job, bool $more, bool $busy = false): JobProgress
    {
        return new JobProgress((string) $job['status'], $more, JobCounters::of((array) $job['counters']), $busy);
    }

    /**
     * A writer's `field: code: message` as a row error.
     *
     * @return array{field?: string, code: string, message: string}
     */
    private static function error(string $text): array
    {
        $parts = explode(': ', $text, 3);
        if (3 === count($parts)) {
            return ['field' => $parts[0], 'code' => $parts[1], 'message' => $parts[2]];
        }

        return ['code' => 'write_failed', 'message' => $text];
    }

    /**
     * The job as the routes show it (spec J16).
     *
     * @param  array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function view(array $job): array
    {
        $templateId = (string) $job['templateId'];
        if (! isset($this->names[$templateId])) {
            $this->names[$templateId] = (string) ($this->templates->find($templateId)['name'] ?? '');
        }

        return [
            'id' => (int) $job['id'],
            'kind' => $job['kind'],
            'status' => $job['status'],
            'dryRun' => $job['dryRun'],
            'dryRunOf' => $job['dryRunOf'],
            'startedAs' => $job['startedAs'],
            'templateId' => $templateId,
            'templateRevision' => $job['templateRevision'],
            'templateName' => '' === $this->names[$templateId] ? null : $this->names[$templateId],
            'origin' => $job['origin'],
            'scheduleId' => $job['scheduleId'],
            'publish' => $job['publish'],
            'force' => $job['force'],
            'source' => ['kind' => $job['sourceKind'], 'id' => '' === $job['sourceRef'] ? null : $job['sourceRef']],
            'format' => $job['format'],
            'counters' => $job['counters'],
            'recordTotal' => $job['recordTotal'],
            'read' => (int) $job['cursor']['seq'],
            // Whether the file it reads is still stored: Resume or Run can only fail without it.
            'sourceStored' => null !== $this->path($job),
            'warnings' => $job['warnings'],
            'error' => $job['error'],
            // Parity slice 7 (spec R15): whether it can be rolled back, what undoes it, what it undoes and does.
            'journal' => true === ($job['stats']['journal'] ?? false),
            'rolledBackBy' => isset($job['stats']['rolledBackBy']) ? (int) $job['stats']['rolledBackBy'] : null,
            'rollbackOf' => 'rollback' === $job['kind'] ? (int) $job['sourceRef'] : null,
            'plan' => 'rollback' === $job['kind'] ? RollbackPlan::ofJob($job)->toArray() : null,
            // Parity slice 8 (spec M15): the missing phase, when the import has one.
            'missing' => self::missingView($job),
            // EmDash Task 30: below this many records the job fails `TOO_FEW_RECORDS`; null without one.
            'minRecords' => MinRecords::of($job['stats']['minRecords'] ?? null),
            // WordPress Task 30: only the records with this key; null for the whole file.
            'onlyKey' => is_string($job['stats']['onlyKey'] ?? null) ? $job['stats']['onlyKey'] : null,
            'createdAt' => $job['createdAt'],
            'updatedAt' => $job['updatedAt'],
            'startedAt' => $job['startedAt'],
            'finishedAt' => $job['finishedAt'],
        ] + (1 < self::slots($job) ? ['childSlots' => self::slots($job)] : []);
    }

    /**
     * A step's time in milliseconds as an agent gives it (EmDash's `budgetMs`, 500 to 25,000), or null.
     */
    private static function budgetMs(mixed $value): ?int
    {
        return is_int($value) && $value >= 500 && $value <= 25000 ? $value : null;
    }

    /**
     * The missing phase as the routes show it, or null.
     *
     * @param  array<string, mixed> $job
     * @return array<string, mixed>|null
     */
    private static function missingView(array $job): ?array
    {
        $m = $job['stats']['missing'] ?? null;
        if (! is_array($m)) {
            return null;
        }
        $limit = $job['stats']['missingLimit'] ?? null;

        return [
            'stage' => (string) ($m['stage'] ?? 'done'),
            'verdict' => $m['verdict'] ?? null,
            'owned' => (int) ($m['owned'] ?? 0),
            'found' => (int) ($m['found'] ?? 0),
            'rows' => (int) ($m['rows'] ?? 0),
            'removed' => (int) ($m['removed'] ?? 0),
            'maxPercent' => is_array($limit) ? (int) ($limit['maxPercent'] ?? 0) : null,
        ];
    }

    /**
     * @param  list<Problem> $problems
     * @return list<array{path: string, message: string, code: ?string}>
     */
    private static function problems(array $problems): array
    {
        return array_map(
            static fn (Problem $p): array => ['path' => $p->path, 'message' => (string) $p, 'code' => $p->code],
            $problems,
        );
    }

    /**
     * The stored template as plain PHP arrays, as the engine reads it.
     *
     * @return array<string, mixed>
     */
    private static function object(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }
}
