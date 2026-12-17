<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Agent;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Schedules\RunVerdict;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\Template;
use stdClass;
use Throwable;

/**
 * The agent tools (parity slice 14): EmDash's eight MCP tools over the services the admin uses. `call()` checks the
 * capability and the input, then runs the tool; every write is `JobRunner::create`, `start` or `step`, so every rule
 * of the admin's routes applies unchanged (spec D1). The rules only an agent works under are EmDash's
 * (`plugin/agent.ts`): saved templates only, no missing phase, a completed agent dry run before any write, one real
 * job per dry run, agent jobs only for `next_batch` (spec D7-D11).
 *
 * Agents never touch users (WordPress.org review, round 2): a template that imports users isn't listed, nor its
 * schedules, and every tool that names it or one of its jobs refuses with `users_not_for_agents`, before anything is
 * fetched, planned, read or written. Agents import content and terms only; users are an administrator's to import.
 */
final class AgentTools
{
    /** `dry_run`'s `text`, in bytes (EmDash's `PASTE_MAX_BYTES`). */
    public const TEXT_MAX_BYTES = 1048576;

    /** A whole request, in bytes (EmDash's `TEMPLATE_BODY_MAX_BYTES`, which `jobs/plan` shares). */
    public const REQUEST_MAX_BYTES = 2097152;

    /** Templates per `list_templates` page (EmDash's `TEMPLATE_PAGE`). */
    public const TEMPLATE_PAGE = 8;

    /** Sources per `list_sources` page (EmDash's `sources/list` page). */
    public const SOURCE_PAGE = 50;

    /** Schedules per `list_schedules` page: every schedule, as EmDash's `MAX_SCHEDULES` page. */
    public const SCHEDULE_PAGE = 100;

    /** Runs shown per schedule (EmDash's `RUNS_SHOWN`). */
    public const RUNS_SHOWN = 5;

    /** EmDash's `XLSX_TEXT_MESSAGE`, with WordPress's word for a URL source. */
    public const XLSX_TEXT_MESSAGE =
        'An XLSX workbook is a binary file and cannot be sent as text; use a saved source instead';

    /** The refusal of a template that imports users, or of one of its jobs. */
    public const USERS_CODE = 'users_not_for_agents';

    public const USERS_MESSAGE = 'Agents can\'t import, change or roll back users, and this template imports users. '
        . 'An administrator can run it from the Imports screen.';

    /** @var Closure(): float */
    private Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Unix seconds; `microtime(true)` by default.
     */
    public function __construct(
        private readonly JobRunner $runner,
        private readonly JobRepository $jobs,
        private readonly RecordRepository $records,
        private readonly TemplateRepository $templates,
        private readonly SourceRepository $sources,
        private readonly ScheduleRepository $schedules,
        private readonly FetchRunner $fetches,
        private readonly StagedFiles $staged,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Runs the tool `$tool` (an EmDash tool name) on `$input`, after the capability check (spec D5) and the input's
     * (spec D6).
     *
     * @return array<string, mixed>
     * @throws AgentError When the tool refuses.
     */
    public function call(string $tool, mixed $input): array
    {
        if (! ToolCatalog::has($tool)) {
            throw new AgentError('unknown_tool', sprintf('There is no tool %s', AgentViews::shown($tool)), 404);
        }
        if (! BaseEndpoint::canManageOptions()) {
            throw new AgentError('forbidden', 'Only a user who can manage options (an administrator) can do this', 403);
        }
        $input = self::input($tool, $input);

        try {
            return match ($tool) {
                'list_templates' => $this->listTemplates($input),
                'get_template' => $this->getTemplate($input),
                'list_sources' => $this->listSources($input),
                'list_schedules' => $this->listSchedules($input),
                'dry_run' => $this->dryRun($input),
                'start_import' => $this->startImport($input),
                'next_batch' => $this->nextBatch($input),
                default => $this->importStatus($input),
            };
        } catch (AgentError $e) {
            throw $e;
        } catch (Throwable) {
            // Review M2 (EmDash's `agentError`): an unexpected failure is `internal_error`, never a fatal or its text.
            throw new AgentError('internal_error', AgentViews::INTERNAL_CALL_MESSAGE, 500);
        }
    }

    /**
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function listTemplates(array $input): array
    {
        $collection = $input['collection'] ?? null;
        $items = [];
        // `all()` is newest first; EmDash lists templates in the order they were created.
        foreach (array_reverse($this->templates->all()) as $row) {
            $target = self::target($row['template'] ?? null);
            if (self::importsUsers($target)) {
                continue;
            }
            $name = AgentViews::collection($target);
            if (is_string($collection) && $collection !== $name) {
                continue;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'description' => (string) $row['description'],
                'collection' => $name,
                'target' => $target,
                'format' => self::format($row['template'] ?? null),
                'revision' => (int) $row['revision'],
            ];
        }

        return self::page($items, $input['cursor'] ?? null, self::TEMPLATE_PAGE);
    }

    /**
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function getTemplate(array $input): array
    {
        $row = $this->templates->find((string) $input['id']);
        if (null === $row) {
            throw new AgentError('template_not_found', 'Template not found', 404);
        }
        self::refuseUsers(self::target($row['template'] ?? null));

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'template' => $row['template'],
            'revision' => (int) $row['revision'],
            'createdAt' => self::iso((string) $row['created_at']),
            'updatedAt' => self::iso((string) $row['updated_at']),
        ];
    }

    /**
     * Every field copied by name (spec D18; EmDash's `sourceSummary`): never a URL, a config or a credential.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function listSources(array $input): array
    {
        $items = [];
        foreach ($this->sources->all() as $row) {
            $url = UrlProvider::KIND === $row['kind'];
            $item = ['id' => (string) $row['id'], 'name' => (string) $row['name']];
            if (! $url) {
                $item['kind'] = (string) $row['kind'];
            }
            $host = $url && is_string($row['url']) ? wp_parse_url($row['url'], PHP_URL_HOST) : null;
            $item['host'] = is_string($host) ? strtolower($host) : '';
            $credentials = is_array($row['config']) ? ($row['config']['credentials'] ?? null) : null;
            $item['credential'] = $url ? null !== $row['credential'] : is_array($credentials) && [] !== $credentials;
            if ($row['lastFetch'] instanceof LastFetch) {
                $fetch = $row['lastFetch']->toArray();
                $item['lastFetch'] = [
                    'at' => (string) $fetch['at'],
                    'status' => (int) $fetch['status'],
                    'bytes' => (int) $fetch['bytes'],
                ];
            }
            if (is_array($row['lastError'])) {
                $item['lastError'] = [
                    'at' => (string) ($row['lastError']['at'] ?? ''),
                    'code' => (string) ($row['lastError']['code'] ?? ''),
                ];
            }
            $item['createdAt'] = self::iso((string) $row['createdAt']);
            $item['updatedAt'] = self::iso((string) $row['updatedAt']);
            $items[] = $item;
        }

        return self::page($items, $input['cursor'] ?? null, self::SOURCE_PAGE);
    }

    /**
     * Every field copied by name (spec D19; EmDash's `scheduleSummary`): never a token, a pin or an address.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function listSchedules(array $input): array
    {
        // One page of rows first, so each schedule's runs are read for that page only (review M5).
        $rows = array_values(array_filter(
            $this->schedules->all(),
            fn (array $row): bool => ! self::importsUsers(self::target(
                $this->templates->find((string) $row['templateId'])['template'] ?? null,
            )),
        ));
        $page = self::page($rows, $input['cursor'] ?? null, self::SCHEDULE_PAGE);
        $items = [];
        foreach ($page['items'] as $row) {
            $item = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'templateId' => (string) $row['templateId'],
                'templateRevision' => (int) $row['templateRevision'],
                'sourceId' => (string) $row['sourceId'],
                'cron' => (string) $row['cron'],
                'enabled' => (bool) $row['enabled'],
                'publish' => (bool) $row['publish'],
            ];
            if (null !== $row['missing']) {
                $item['missing'] = is_array($row['missing'])
                    ? ['maxPercent' => (int) ($row['missing']['maxPercent'] ?? 0)]
                    : $row['missing'];
            }
            if (null !== $row['minRecords']) {
                $item['minRecords'] = (int) $row['minRecords'];
            }
            if (is_array($row['pause'])) {
                $item['pause'] = self::picked($row['pause'], ['reason', 'at', 'jobId']);
            }
            $item['due'] = null !== $row['due'];
            if (is_array($row['current']) && isset($row['current']['jobId'])) {
                $item['runningJobId'] = (int) $row['current']['jobId'];
            }
            $item['trigger'] = null !== $row['triggerTokenHash'];
            if (is_array($row['lastLaunch'])) {
                $item['lastLaunch'] = self::picked($row['lastLaunch'], ['at', 'outcome', 'jobId', 'errorCode']);
            }
            $item['runs'] = $this->runs((string) $row['id']);
            $item['runCount'] = count($item['runs']);
            $item['launchFailures'] = (int) $row['launchFailures'];
            $item['nextRunAt'] = $row['nextRunAt'];
            $item['revision'] = (int) $row['revision'];
            $item['createdAt'] = $row['createdAt'];
            $item['updatedAt'] = $row['updatedAt'];
            $items[] = $item;
        }
        $page['items'] = $items;

        return $page;
    }

    /**
     * The schedule's newest finished runs with their counts (`SchedulesEndpoint::runs`, without who was told).
     *
     * @return list<array<string, mixed>>
     */
    private function runs(string $scheduleId): array
    {
        $runs = [];
        foreach ($this->jobs->finishedOfSchedule($scheduleId, self::RUNS_SHOWN) as $job) {
            $counters = $job['counters'];
            $run = [
                'jobId' => (int) $job['id'],
                'at' => (string) ($job['finishedAt'] ?? $job['updatedAt']),
                'outcome' => RunVerdict::of($job)['outcome'] ?? (string) $job['status'],
                'counters' => [
                    'created' => (int) ($counters['created'] ?? 0),
                    'updated' => (int) ($counters['updated'] ?? 0),
                    'unchanged' => (int) ($counters['unchanged'] ?? 0),
                    'failed' => (int) ($counters['failed'] ?? 0),
                    'conflict' => (int) ($counters['conflict'] ?? 0),
                    'locked' => (int) ($counters['locked'] ?? 0),
                    'removed' => (int) ($counters['removed'] ?? 0),
                ],
            ];
            if (isset($job['stats']['rolledBackBy'])) {
                $run['rolledBack'] = ['by' => (int) $job['stats']['rolledBackBy']];
            }
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * `dry_run` (spec D7-D9; EmDash's `planJob`): a dry run of the agent's text or of a saved source, fetched now.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function dryRun(array $input): array
    {
        $text = $input['text'] ?? null;
        $sourceId = $input['sourceId'] ?? null;
        if ((null === $text) === (null === $sourceId)) {
            throw new AgentError('invalid_input', 'Set exactly one of text and sourceId', 400);
        }
        $templateId = (string) $input['templateId'];
        $row = $this->templates->find($templateId);
        if (null === $row) {
            throw new AgentError('template_not_found', 'Template not found', 404);
        }
        self::refuseUsers(self::target($row['template'] ?? null));
        $revision = $input['templateRevision'] ?? null;
        if (null !== $revision && (int) $revision !== (int) $row['revision']) {
            throw new AgentError('template_changed', sprintf(
                'Template %s is at revision %d, not %d; read it again',
                $templateId,
                (int) $row['revision'],
                (int) $revision,
            ), 409, ['revision' => (int) $row['revision']]);
        }
        $options = ['dryRun' => true, 'origin' => 'agent'];
        if (is_bool($input['publish'] ?? null)) {
            $options['publish'] = $input['publish'];
        }
        if (is_int($input['budgetMs'] ?? null)) {
            $options['budgetMs'] = $input['budgetMs'];
        }
        $plain = self::plain($row['template'] ?? null);
        if (is_array($plain['rules']['missing'] ?? null)) {
            // Agent imports never remove entries (EmDash's `agentOptions`); refused on a template without the rule.
            $options['missing'] = false;
        }

        $id = is_string($text)
            ? $this->planText($templateId, $text, $plain, $options)
            : $this->planSource($templateId, (string) $sourceId, $row['template'] ?? null, $options);

        return ['job' => $this->summary($id)];
    }

    /**
     * Stages the text where nothing is served and makes the dry run over it; a refused dry run deletes it at once.
     *
     * @param  array<string, mixed>                                                                 $template
     * @param  array{dryRun: bool, origin: string, publish?: bool, budgetMs?: int, missing?: false} $options
     * @throws AgentError When the text is refused or the dry run can't be made.
     */
    private function planText(string $templateId, string $text, array $template, array $options): int
    {
        if (strlen($text) > self::TEXT_MAX_BYTES) {
            throw new AgentError('too_large', sprintf(
                'The text is %d bytes; at most %d are allowed',
                strlen($text),
                self::TEXT_MAX_BYTES,
            ), 413);
        }
        if ('xlsx' === ($template['source']['format'] ?? null)) {
            throw new AgentError('invalid_format', self::XLSX_TEXT_MESSAGE, 400);
        }
        $part = $this->staged->newPartName();
        try {
            $path = $this->staged->partPath($part);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- the staged store
            if (false === file_put_contents($path, $text)) {
                throw new AgentError('internal_error', 'The text could not be stored', 500);
            }
            $stagedId = $this->staged->stage($path);
        } catch (AgentError $e) {
            $this->staged->deletePart($part);
            throw $e;
        } catch (Throwable) {
            $this->staged->deletePart($part);
            throw new AgentError('internal_error', 'The text could not be stored', 500);
        }
        try {
            return $this->runner->create($templateId, new JobSource(JobSource::TEXT, $stagedId), $options);
        } catch (JobException $e) {
            // EmDash Ruling 28: refused data doesn't wait for retention.
            $this->staged->delete($stagedId);
            throw self::fromJob($e);
        }
    }

    /**
     * Fetches the source now with the template's paging, one step per call (spec D8), then makes the dry run over
     * its latest staged file.
     *
     * @param  array{dryRun: bool, origin: string, publish?: bool, budgetMs?: int, missing?: false} $options
     * @throws AgentError When the fetch fails or continues, or the dry run can't be made.
     */
    private function planSource(string $templateId, string $sourceId, mixed $template, array $options): int
    {
        if (null === $this->sources->find($sourceId)) {
            throw new AgentError('source_not_found', 'sourceId names no source', 404);
        }
        $paged = is_array($template) ? Paging::of($template['source'] ?? null) : null;
        try {
            $outcome = $this->fetches->step($sourceId, false, FetchRunner::WEB_YIELD_SECONDS, $paged);
        } catch (ProviderError $e) {
            throw new AgentError($e->errorCode, AgentViews::shown($e->getMessage()), $e->httpStatus);
        }
        if (! $outcome->done) {
            throw new AgentError('fetch_continues', sprintf(
                'The source is still being fetched (step %d, %d bytes so far); call dry_run again with the same '
                . 'input to continue',
                $outcome->step,
                $outcome->bytes,
            ), 409, ['step' => $outcome->step, 'bytes' => $outcome->bytes, 'retryAfterMs' => 0]);
        }
        try {
            return $this->runner->create($templateId, new JobSource(JobSource::SOURCE, $sourceId), $options);
        } catch (JobException $e) {
            throw self::fromJob($e);
        }
    }

    /**
     * `start_import` (spec D10; EmDash's `startFromDryRun`).
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function startImport(array $input): array
    {
        $dryRunId = (int) $input['dryRunId'];
        $dry = $this->jobs->find($dryRunId);
        if (null === $dry) {
            throw new AgentError('job_not_found', sprintf('Job %d not found', $dryRunId), 404);
        }
        self::refuseUsers(self::target($this->runner->template($dryRunId)));
        if (! $dry['dryRun'] || 'agent' !== $dry['origin'] || 'rollback' === $dry['kind']) {
            throw new AgentError('not_a_dry_run', sprintf('Job %d is not a dry run made with dry_run', $dryRunId), 400);
        }
        if (null !== $dry['startedAs']) {
            $started = $this->jobs->find((int) $dry['startedAs']);
            if (null !== $started && isset($started['stats']['rolledBackBy'])) {
                throw new AgentError('dry_run_used', sprintf(
                    'The import started from dry run %d was rolled back; run dry_run again',
                    $dryRunId,
                ), 409, ['jobId' => (int) $started['id']]);
            }
        }
        $options = is_int($input['budgetMs'] ?? null) ? ['budgetMs' => $input['budgetMs']] : [];
        try {
            $id = $this->runner->start($dryRunId, $options);
        } catch (JobException $e) {
            throw self::fromJob($e);
        }

        return ['job' => $this->summary($id)];
    }

    /**
     * `next_batch` (spec D11; EmDash's `stepAgentJob`).
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function nextBatch(array $input): array
    {
        $id = (int) $input['id'];
        $job = $this->jobs->find($id);
        if (null === $job) {
            throw new AgentError('job_not_found', sprintf('Job %d not found', $id), 404);
        }
        self::refuseUsers(self::target($this->runner->template($id)));
        // A rollback is never the agent's: Rollback makes it with the admin's or the API's origin.
        if ('agent' !== $job['origin']) {
            throw new AgentError(
                'job_not_agent',
                sprintf('Job %d was not created by dry_run or start_import', $id),
                403,
            );
        }
        if (in_array($job['status'], ['created', 'running'], true)) {
            $budget = $job['stats']['budgetMs'] ?? null;
            try {
                $this->runner->step($id, is_int($budget) ? $budget / 1000 : null);
            } catch (JobException $e) {
                throw self::fromJob($e);
            } catch (Throwable) {
                throw new AgentError('internal_error', AgentViews::INTERNAL_JOB_MESSAGE, 500);
            }
        }

        return AgentViews::step((array) $this->runner->get($id), (array) $this->jobs->find($id), ($this->clock)());
    }

    /**
     * `import_status` (spec D13-D14; EmDash's `readJobStatus`): any job, and a page of one outcome's rows.
     *
     * @param  array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function importStatus(array $input): array
    {
        $id = (int) $input['id'];
        if (null === $this->jobs->find($id)) {
            throw new AgentError('job_not_found', sprintf('Job %d not found', $id), 404);
        }
        self::refuseUsers(self::target($this->runner->template($id)));
        $out = ['job' => $this->summary($id)];
        $status = $input['records'] ?? null;
        if (! is_string($status)) {
            return $out;
        }
        $cursor = $input['cursor'] ?? null;
        if (null !== $cursor && 1 !== preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $cursor)) {
            throw new AgentError('invalid_cursor', 'The cursor is not one this tool gave', 400);
        }
        $after = null === $cursor ? -1 : (int) $cursor;
        $rows = $this->records->page($id, $after, AgentViews::RECORD_PAGE + 1, $status);
        $kind = (string) $out['job']['kind'];
        $items = array_map(
            static fn (RecordRow $row): array => AgentViews::record($row, $kind),
            array_slice($rows, 0, AgentViews::RECORD_PAGE),
        );
        $page = ['items' => $items, 'hasMore' => count($rows) > AgentViews::RECORD_PAGE];
        if ($page['hasMore'] && [] !== $items) {
            $page['cursor'] = (string) $items[count($items) - 1]['seq'];
        }
        $out['records'] = $page;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(int $id): array
    {
        $view = $this->runner->get($id);
        $row = $this->jobs->find($id);
        if (null === $view || null === $row) {
            throw new AgentError('job_not_found', sprintf('Job %d not found', $id), 404);
        }

        return AgentViews::job($view, $row, self::target($this->runner->template($id)), ($this->clock)());
    }

    /**
     * The input as an array, checked against the tool's schema with WordPress's own validator (spec D6).
     *
     * @return array<string, mixed>
     * @throws AgentError `invalid_input`.
     */
    private static function input(string $tool, mixed $input): array
    {
        if (null === $input) {
            $input = [];
        }
        if ($input instanceof stdClass) {
            $input = json_decode((string) wp_json_encode($input), true);
        }
        if (! is_array($input) || ([] !== $input && array_is_list($input))) {
            throw new AgentError('invalid_input', 'The input is a JSON object', 400);
        }
        $valid = rest_validate_value_from_schema($input, ToolCatalog::inputSchema($tool), 'input');
        if (is_wp_error($valid)) {
            throw new AgentError('invalid_input', AgentViews::shown($valid->get_error_message()), 400);
        }

        return $input;
    }

    /**
     * One page of `$items` from the offset `$cursor` gives.
     *
     * @template T
     * @param  list<T> $items
     * @return array{items: list<T>, cursor?: string, hasMore: bool}
     * @throws AgentError `invalid_cursor`.
     */
    private static function page(array $items, mixed $cursor, int $size): array
    {
        if (null !== $cursor && 1 !== preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $cursor)) {
            throw new AgentError('invalid_cursor', 'The cursor is not one this tool gave', 400);
        }
        $from = null === $cursor ? 0 : (int) $cursor;
        $page = ['items' => array_slice($items, $from, $size)];
        $more = $from + $size < count($items);
        if ($more) {
            $page['cursor'] = (string) ($from + $size);
        }
        $page['hasMore'] = $more;

        return $page;
    }

    /**
     * A job's refusal, its message and details redacted.
     */
    private static function fromJob(JobException $e): AgentError
    {
        $details = self::redacted($e->data);

        return new AgentError(
            $e->errorCode,
            AgentViews::shown($e->getMessage()),
            $e->status,
            is_array($details) ? $details : [],
        );
    }

    /**
     * Every string at any depth, redacted (EmDash's `redactDetail`).
     */
    private static function redacted(mixed $value): mixed
    {
        if (is_string($value)) {
            return AgentViews::shown($value);
        }
        if (is_array($value)) {
            return array_map([self::class, 'redacted'], $value);
        }

        return $value;
    }

    /**
     * The keys of `$from` that `$keys` names and that are set.
     *
     * @param  array<string, mixed> $from
     * @param  list<string>         $keys
     * @return array<string, mixed>
     */
    private static function picked(array $from, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (null !== ($from[$key] ?? null)) {
                $out[$key] = $from[$key];
            }
        }

        return $out;
    }

    /**
     * Whether the target is users.
     *
     * @param array<string, mixed>|null $target
     */
    private static function importsUsers(?array $target): bool
    {
        return 'user' === ($target['entity'] ?? null);
    }

    /**
     * @param  array<string, mixed>|null $target
     * @throws AgentError `users_not_for_agents` when the target is users.
     */
    private static function refuseUsers(?array $target): void
    {
        if (self::importsUsers($target)) {
            throw new AgentError(self::USERS_CODE, self::USERS_MESSAGE, 403);
        }
    }

    /**
     * The template's `target`, or null.
     *
     * @return array<string, mixed>|null
     */
    private static function target(mixed $template): ?array
    {
        $target = self::plain($template)['target'] ?? null;

        return is_array($target) ? $target : null;
    }

    private static function format(mixed $template): ?string
    {
        try {
            return Template::fromValidated(self::plain($template))->format();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The template as plain PHP arrays.
     *
     * @return array<string, mixed>
     */
    private static function plain(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }

    /**
     * A MySQL `DATETIME` in UTC as ISO 8601.
     */
    private static function iso(string $mysql): string
    {
        $at = strtotime($mysql . ' UTC');

        return false === $at ? $mysql : gmdate('Y-m-d\TH:i:s.000\Z', $at);
    }
}
