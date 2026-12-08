<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\CsvResponse;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\LogCsv;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Notifications\NotificationRepository;
use FluxImporter\Template\TemplateSize;
use JsonException;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/jobs` (parity slice 6, spec J16): the paged lists of imports and dry runs, creating a dry run, one
 * step of a job, the real run of a dry run, pause, resume and cancel, a job's record rows, and an import's rollback
 * (parity slice 7), and a job's log as CSV (parity slice 12). A real run starts only from a dry run here (spec J11):
 * `POST jobs` makes dry runs.
 */
final class JobsEndpoint extends BaseEndpoint
{
    private const LIST_LIMIT = 20;
    private const LIST_MAX = 100;
    private const RECORDS_LIMIT = 50;
    private const RECORDS_MAX = 200;

    /** The log CSV's row count, sent before its body (parity slice 12, fix round 1). */
    public const LOG_ROWS = 'X-Flux-Log-Rows';

    public function __construct(
        private readonly JobRunner $jobs,
        private readonly RecordRepository $records,
        private readonly Rollback $rollback,
        private readonly ?NotificationRepository $notifications = null,
        private readonly ?LogCsv $log = null
    ) {
    }

    public function register(): void
    {
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('jobs', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('jobs', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('jobs/(?P<id>\d+)', ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute('jobs/(?P<id>\d+)/run', ['methods' => 'POST', 'callback' => [$this, 'run']]);
        $this->registerRoute('jobs/(?P<id>\d+)/start', ['methods' => 'POST', 'callback' => [$this, 'start']]);
        $this->registerRoute(
            'jobs/(?P<id>\d+)/(?P<action>pause|resume|cancel)',
            ['methods' => 'POST', 'callback' => [$this, 'transition']],
        );
        $this->registerRoute('jobs/(?P<id>\d+)/records', ['methods' => 'GET', 'callback' => [$this, 'listRecords']]);
        $this->registerRoute('jobs/(?P<id>\d+)/rollback', ['methods' => 'POST', 'callback' => [$this, 'rollback']]);
        $this->registerRoute('jobs/(?P<id>\d+)/log\.csv', [
            'methods'  => 'GET',
            'callback' => [$this, 'logCsv'],
            'args'     => [
                'status' => ['type' => 'string', 'enum' => [RecordRow::WRITING, ...RecordRow::FINAL]],
            ],
        ]);
        if (! has_filter('rest_pre_serve_request', [CsvResponse::class, 'serve'])) {
            add_filter('rest_pre_serve_request', [CsvResponse::class, 'serve'], 10, 3);
        }
    }

    /**
     * `GET jobs/<id>/log.csv` (parity slice 12; EmDash `jobs/log.csv`): the job's records in `LogCsv::COLUMNS` order,
     * all of them or those of `status`, as the file `fluximporter-<id>.csv`. It is streamed a page of rows at a time,
     * so it has no size cap (EmDash, which builds it in memory, refuses one over 8 MiB with `LOG_TOO_LARGE`). The
     * `X-Flux-Log-Rows` header gives the row count before the body, so the admin can refuse a file cut off part-way.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function logCsv(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $log = $this->log;
        $job = $log?->job((int) $request->get_param('id'));
        if (null === $log || null === $job) {
            return $this->error('job_not_found', 'Job not found', 404);
        }
        $status = $request->get_param('status');
        $status = is_string($status) && '' !== $status ? $status : null;

        return new CsvResponse(
            sprintf('fluximporter-%d.csv', (int) $job['id']),
            static function ($out, Closure $sent) use ($log, $job, $status): void {
                $log->write($job, $status, $out, $sent);
            },
            [self::LOG_ROWS => (string) $log->rows((int) $job['id'], $status)],
        );
    }

    public function list(WP_REST_Request $request): WP_REST_Response
    {
        $dryRun = rest_sanitize_boolean((string) ($request->get_param('dryRun') ?? ''));
        $limit = self::bounded($request->get_param('limit'), self::LIST_LIMIT, self::LIST_MAX);
        $cursor = $request->get_param('cursor');
        $before = is_numeric($cursor) ? max(0, (int) $cursor) : 0;
        $page = $this->jobs->page($dryRun, $before, $limit);
        $last = end($page['items']);
        $answer = ['items' => $page['items'], 'hasMore' => $page['hasMore'], 'total' => $page['total']];
        if ($page['hasMore'] && is_array($last)) {
            $answer['cursor'] = (string) $last['id'];
        }

        return new WP_REST_Response($answer);
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $templateId = $request->get_param('templateId');
        $inline = $this->inlineTemplate($request);
        if ($inline instanceof WP_Error) {
            return $inline;
        }
        if (null !== $inline && null !== $templateId) {
            return $this->error('invalid_options', 'Give templateId or template, not both', 400);
        }
        if (null === $inline && (! is_string($templateId) || '' === $templateId)) {
            return $this->error('invalid_options', 'templateId names the template to run, or template holds it', 400);
        }
        $sourceId = $request->get_param('sourceId');
        $fileId = $request->get_param('fileId');
        if (null !== $sourceId && null !== $fileId) {
            return $this->error('invalid_options', 'Give fileId or sourceId, not both', 400);
        }
        if (null !== $sourceId && ! is_string($sourceId)) {
            return $this->error('invalid_options', 'sourceId is the id of a source', 400);
        }
        if (null === $sourceId && ! is_numeric($fileId)) {
            return $this->error('invalid_options', 'fileId or sourceId names what to read', 400);
        }
        $dryRun = rest_sanitize_boolean((string) ($request->get_param('dryRun') ?? ''));
        // WordPress Task 30 (EmDash Task 34): dry run a saved source's latest staged file again, without a fetch. Its
        // real run is the dry run's own (`jobs/{id}/start`, which imports the file the dry run read).
        $reuseStaged = self::flag($request->get_param('reuseStaged'));
        if ($reuseStaged) {
            $refused = match (true) {
                null === $sourceId => 'reuseStaged needs sourceId',
                self::flag($request->get_param('force')) => 'reuseStaged takes no force: it makes no fetch',
                ! $dryRun => 'reuseStaged makes a dry run; import it with jobs/{id}/start',
                default => null,
            };
            if (null !== $refused) {
                return $this->error('invalid_options', $refused, 400);
            }
        }
        if (true !== $dryRun) {
            return $this->error(
                'dry_run_required',
                'A real run starts from a finished dry run: create a dry run, then POST jobs/{id}/start',
                409,
            );
        }
        $source = null !== $sourceId
            ? new JobSource(JobSource::SOURCE, $sourceId)
            : new JobSource(JobSource::UPLOAD, (string) (int) $fileId);
        $options = ['dryRun' => true, 'origin' => 'wizard' === $request->get_param('origin') ? 'wizard' : 'api'];
        if ($reuseStaged) {
            $options['reuseStaged'] = true;
        }
        // WordPress Task 30: 1 to 256 characters once trimmed; the runner checks it (`invalid_options`).
        $onlyKey = $request->get_param('onlyKey');
        if (null !== $onlyKey) {
            $options['onlyKey'] = $onlyKey;
        }
        if (null !== $inline) {
            // A one-off run (Task 15): the template the wizard holds, run without saving it.
            $options['template'] = $inline['template'];
            $templateId = '';
        }
        $delimiter = $request->get_param('delimiter');
        if (is_string($delimiter) && '' !== $delimiter) {
            $options['delimiter'] = $delimiter;
        }
        // Parity slice 8 (spec M7): false, or { maxPercent }; the runner checks it against the template.
        $missing = $request->get_param('missing');
        if (null !== $missing) {
            $options['missing'] = $missing;
        }
        // EmDash Task 30: a whole number from 1 to 1,000,000; the runner checks it (`invalid_options`).
        $minRecords = $request->get_param('minRecords');
        if (null !== $minRecords) {
            $options['minRecords'] = $minRecords;
        }
        $publish = $request->get_param('publish');
        if (is_bool($publish)) {
            $options['publish'] = $publish;
        } elseif (is_scalar($publish)) {
            $options['publish'] = rest_sanitize_boolean((string) $publish);
        }
        try {
            $id = $this->jobs->create((string) $templateId, $source, $options);
        } catch (JobException $e) {
            return $this->fromException($e);
        }

        return new WP_REST_Response($this->jobs->get($id), 201);
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $job = $this->jobs->get($id);
        if (null === $job) {
            return $this->error('job_not_found', 'Job not found', 404);
        }
        // WordPress Task 27 (EmDash `Job.notifications`): each email sent about the run, `{kind, to, at, ok, error?}`.
        $job['notifications'] = $this->notifications?->forJob($id) ?? [];
        // WordPress Task 30: the template the job ran, which "Dry run the whole file again" runs for a one-off import.
        $job['template'] = $this->jobs->template($id);

        return new WP_REST_Response($job);
    }

    public function run(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        try {
            $progress = $this->jobs->step($id);
        } catch (JobException $e) {
            return $this->fromException($e);
        }

        return new WP_REST_Response(
            ['more' => $progress->more, 'busy' => $progress->busy] + (array) $this->jobs->get($id),
        );
    }

    public function start(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $dryRunId = (int) $request->get_param('id');
        $before = $this->jobs->get($dryRunId);
        try {
            $id = $this->jobs->start($dryRunId);
        } catch (JobException $e) {
            return $this->fromException($e);
        }

        return new WP_REST_Response($this->jobs->get($id), $id === ($before['startedAs'] ?? null) ? 200 : 201);
    }

    public function transition(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $action = (string) $request->get_param('action');
        try {
            if ('resume' === $action) {
                // Continue takes up a rollback whose import was never marked (WordPress Ruling 34).
                $this->rollback->adopt($id);
            }
            $job = $this->jobs->transition($id, $action);
        } catch (JobException $e) {
            return $this->fromException($e);
        }

        return new WP_REST_Response($job);
    }

    /**
     * A rollback of the import (parity slice 7, spec R15): a dry one (`dryRun`), which the caller steps to count what a
     * rollback would do, or the real one, which the caller steps to its end.
     */
    public function rollback(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        $dryRun = rest_sanitize_boolean((string) ($request->get_param('dryRun') ?? ''));
        $origin = 'wizard' === $request->get_param('origin') ? 'wizard' : 'api';
        try {
            $rollbackId = $dryRun ? $this->rollback->dry($id, $origin) : $this->rollback->start($id, $origin);
        } catch (JobException $e) {
            return $this->fromException($e);
        }

        return new WP_REST_Response($this->jobs->get($rollbackId), 201);
    }

    public function listRecords(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');
        if (null === $this->jobs->get($id)) {
            return $this->error('job_not_found', 'Job not found', 404);
        }
        $after = $request->get_param('after');
        $afterSeq = is_numeric($after) ? (int) $after : -1;
        $limit = self::bounded($request->get_param('limit'), self::RECORDS_LIMIT, self::RECORDS_MAX);
        $status = $request->get_param('status');
        $filter = 'change' === $request->get_param('filter') ? RecordRepository::CHANGE : null;
        if (is_string($status) && '' !== $status) {
            $filter = $status;
        }
        $rows = $this->records->page($id, $afterSeq, $limit + 1, $filter);
        $items = array_map(static fn (RecordRow $r): array => $r->toArray(), array_slice($rows, 0, $limit));
        $answer = [
            'items' => $items,
            'hasMore' => count($rows) > $limit,
            'total' => $this->records->count($id, $filter),
        ];
        if ($answer['hasMore'] && [] !== $items) {
            $answer['cursor'] = (string) $items[count($items) - 1]['seq'];
        }

        return new WP_REST_Response($answer);
    }

    /**
     * The body's `template`, decoded so that an empty object stays an object (as `templates` reads one), or null when
     * the body has none. A body over the templates routes' cap is refused before it is decoded.
     *
     * @param  WP_REST_Request<array<string, mixed>> $request
     * @return array{template: mixed}|WP_Error|null
     */
    private function inlineTemplate(WP_REST_Request $request): array|WP_Error|null
    {
        if (null === $request->get_param('template')) {
            return null;
        }
        $size = strlen((string) $request->get_body());
        if ($size > TemplatesEndpoint::BODY_MAX_BYTES) {
            return $this->error(TemplateSize::CODE, sprintf(
                'The request is %d bytes; at most %d are allowed',
                $size,
                TemplatesEndpoint::BODY_MAX_BYTES,
            ), TemplateSize::STATUS);
        }
        try {
            $body = JsonValue::decodeTemplate((string) $request->get_body());
        } catch (JsonException) {
            $body = $request->get_json_params();
        }
        if ($body instanceof stdClass) {
            $body = get_object_vars($body);
        }

        return ['template' => is_array($body) && array_key_exists('template', $body)
            ? $body['template']
            : $request->get_param('template')];
    }

    /**
     * A boolean option as JSON or a query string sends it.
     */
    private static function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : is_scalar($value) && rest_sanitize_boolean((string) $value);
    }

    private static function bounded(mixed $value, int $default, int $max): int
    {
        return is_numeric($value) ? max(1, min($max, (int) $value)) : $default;
    }

    private function fromException(JobException $e): WP_Error
    {
        return $this->error($e->errorCode, $e->getMessage(), $e->status, $e->data);
    }
}
