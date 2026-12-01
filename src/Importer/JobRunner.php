<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Core\Exceptions\ChunkFailedException;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Sources\Readers\CsvReader;
use FluxImporter\Sources\Readers\ReaderError;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Storage\Repositories\LogRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\Problem;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\WordPressSite;
use InvalidArgumentException;
use Throwable;

/**
 * A job: a template run over one file (spec S16). `create()` checks the template against this site, reads the file
 * and queues its records in chunks; `run()` processes the next chunk within the step budget. A job is a row of
 * `fluximporter_logs` keyed by the template's id; its records are queued under that id, so one template runs one job
 * at a time. Slice 6 replaces this with EmDash's jobs.
 */
final class JobRunner
{
    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly LogRepository $logs,
        private readonly ChunkQueueInterface $queue,
        private readonly ChunkedProcessor $processor,
        private readonly ReaderFactory $readers,
        private readonly TemplateValidator $validator,
        private readonly SettingsStore $settings
    ) {
    }

    /**
     * Creates a job of template `$templateId` over the file at `$path`.
     *
     * @param  array{delimiter?: string|null, publish?: bool, launch?: string} $options `launch`: the marker of the
     *                                                                       schedule launch that creates the job.
     * @return array<string, mixed> The job.
     * @throws JobException When the template can't run here or the file can't be read.
     */
    public function create(string $templateId, string $path, array $options = []): array
    {
        $row = $this->templates->find($templateId);
        if (null === $row) {
            throw new JobException('template_not_found', 'Template not found', 404);
        }
        $template = $this->runnable($row);
        $publish = $options['publish'] ?? true;
        if (! $publish && null !== $template->publishAt()) {
            throw new JobException(
                'invalid_options',
                'publish: false would write drafts, but the template schedules posts with publishAt',
                400,
            );
        }
        if (null !== $this->logs->findActiveByImporter($templateId)) {
            throw new JobException(
                'job_in_progress',
                'A job of this template is already pending, running or paused',
                409,
            );
        }

        $delimiter = $options['delimiter'] ?? null;
        $problem = null === $delimiter ? null : CsvReader::delimiterProblem($delimiter);
        if (null !== $problem) {
            throw new JobException('invalid_options', 'The options are invalid', 400, ['problems' => [$problem]]);
        }
        [$items, $sourceWarnings] = $this->read(
            $template,
            $path,
            null === $delimiter ? [] : ['delimiter' => $delimiter],
        );

        $this->queue->purge($templateId);
        $chunks = array_chunk($items, max(1, $this->settings->chunkSize()));
        foreach ($chunks as $i => $chunk) {
            $this->queue->enqueue($templateId, $i, $chunk);
        }
        $warnings = array_merge($this->validator->jobWarnings($template), $sourceWarnings);
        $jobId = $this->logs->create([
            'importer_id'   => $templateId,
            'status'        => 'pending',
            'total_records' => count($items),
            'total_chunks'  => count($chunks),
            'stats'         => [
                'cursor'    => ['chunk_index' => 0, 'resume_offset' => 0],
                'options'   => ['publish' => $publish, 'delimiter' => $delimiter],
                'launch'    => is_string($options['launch'] ?? null) ? $options['launch'] : null,
                'processed' => 0,
                'created'   => 0,
                'updated'   => 0,
                'skipped'   => 0,
                'filtered'  => 0,
                'failed'    => 0,
                'errors'    => [],
                'warnings'  => $warnings,
            ],
        ]);

        // §19.4 freezes `(string $importerId, array $config)`; the template's source block stands where the
        // importer's source config was. Guarded as before: a listener that raises ends the job, not the site.
        try {
            do_action('flux_importer/import/started', $templateId, $template->source());
        } catch (Throwable $e) {
            $this->logs->mergeStats($jobId, [
                'errors'  => ['run_failed:' . $e->getMessage()],
                'failure' => ['message' => $e->getMessage(), 'type' => $e::class, 'chunk_index' => null],
            ]);
            $this->logs->update($jobId, ['status' => 'failed', 'completed_at' => gmdate('Y-m-d H:i:s')]);
            do_action('flux_importer/import/failed', $templateId, $e);
            throw new JobException('import_failed', 'The job stopped on an error and has been marked failed', 500);
        }

        return (array) $this->get($jobId);
    }

    /**
     * Processes the next chunk of job `$jobId`, within `$seconds` when given (the step budget by default), and
     * returns the job.
     *
     * @return array<string, mixed>
     * @throws JobException When the job doesn't exist, isn't active, or a record raised.
     */
    public function run(int $jobId, ?float $seconds = null): array
    {
        $log = $this->logs->find($jobId);
        if (null === $log) {
            throw new JobException('job_not_found', 'Job not found', 404);
        }
        if (! in_array((string) ($log['status'] ?? ''), ['pending', 'running', 'paused'], true)) {
            throw new JobException('not_runnable', 'The job has ended', 409);
        }
        $templateId = (string) $log['importer_id'];
        $row = $this->templates->find($templateId);
        if (null === $row) {
            throw new JobException('template_not_found', 'The job\'s template was deleted', 404);
        }
        $template = Template::fromValidated(self::object($row['template']));
        $stats = is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $cursor = is_array($stats['cursor'] ?? null) ? $stats['cursor'] : [];
        $chunkIndex = (int) ($cursor['chunk_index'] ?? 0);
        $options = is_array($stats['options'] ?? null) ? $stats['options'] : [];

        $update = ['status' => 'running'];
        if ('pending' === (string) $log['status']) {
            $update['started_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->logs->update($jobId, $update);

        try {
            $result = $this->processor->processChunk(
                $templateId,
                $chunkIndex,
                (int) ($cursor['resume_offset'] ?? 0),
                $template,
                $this->context($template, false !== ($options['publish'] ?? true)),
                $seconds,
            );
        } catch (Throwable $e) {
            $this->fail($jobId, $templateId, $chunkIndex, $e);
        }

        $accumulated = self::accumulate($stats, $result->stats);
        $this->logs->mergeStats($jobId, $accumulated);
        $this->logs->updateCursor($jobId, $result->nextChunkIndex, $result->resumeOffset);

        if ('completed' === $result->status) {
            try {
                do_action('flux_importer/import/chunk_completed', $templateId, $chunkIndex, $accumulated);
            } catch (Throwable $e) {
                $this->fail($jobId, $templateId, $chunkIndex, $e);
            }
        }

        $current = $this->logs->find($jobId);
        $cancelled = 'cancelled' === (string) ($current['status'] ?? '');
        $done = 'chunk_not_found' === $result->status
            || ('completed' === $result->status && $result->nextChunkIndex >= (int) ($log['total_chunks'] ?? 0));
        if (! $cancelled) {
            if ($done) {
                $this->logs->update($jobId, ['status' => 'completed', 'completed_at' => gmdate('Y-m-d H:i:s')]);
                $this->queue->purge($templateId);
                $final = $this->logs->find($jobId);
                do_action(
                    'flux_importer/import/completed',
                    $templateId,
                    is_array($final['stats'] ?? null) ? $final['stats'] : [],
                );
            } elseif ('paused' === $result->status) {
                $this->logs->update($jobId, ['status' => 'paused']);
            }
        }

        return (array) $this->get($jobId);
    }

    /**
     * Runs the job's chunks until it ends (the CLI, spec S16).
     *
     * @param  (callable(array<string, mixed>): void)|null $progress Called after each step with the job.
     * @return array<string, mixed>
     * @throws JobException As run() does.
     */
    public function runToEnd(int $jobId, ?callable $progress = null): array
    {
        do {
            $job = $this->run($jobId);
            if (null !== $progress) {
                $progress($job);
            }
        } while (in_array($job['status'], ['running', 'paused'], true));

        return $job;
    }

    /**
     * The template's unfinished job (pending, running or paused) as the routes show it, or null.
     *
     * @return array<string, mixed>|null
     */
    public function active(string $templateId): ?array
    {
        $log = $this->logs->findActiveByImporter($templateId);

        return null === $log ? null : self::view($log);
    }

    /**
     * The job as the routes show it, or null.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $jobId): ?array
    {
        $log = $this->logs->find($jobId);

        return null === $log ? null : self::view($log);
    }

    /**
     * The newest jobs first.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50): array
    {
        return array_map([self::class, 'view'], $this->logs->recent($limit));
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
     * @param  array<string, mixed> $row A template row.
     * @throws JobException When the template is invalid, doesn't fit this site, or waits for a filter rewrite.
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

    /**
     * Every record of the file as a queue item, and the reader's warnings (an XLSX conversion's).
     *
     * @param  array<string, mixed> $options
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     * @throws JobException When the file can't be read; `too_large` (413) when it, or what it converts to, is over
     *     its limit.
     */
    private function read(Template $template, string $path, array $options): array
    {
        try {
            $reader = $this->readers->for($template->format());
        } catch (InvalidArgumentException) {
            throw new JobException('unsupported_format', sprintf(
                '%s files arrive in a later version of Flux Importer for WordPress',
                strtoupper($template->format()),
            ), 422);
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new JobException('file_not_found', 'The file could not be read', 404);
        }
        $items = [];
        foreach ($reader->records($path, $template->source(), $options) as $seq => $value) {
            if ($value instanceof ReaderError) {
                if ($value->fatal && 'too_large' === $value->code) {
                    throw new JobException('too_large', $value->message, 413);
                }
                if ($value->fatal) {
                    throw new JobException('source_error', $value->message, 422, ['code' => $value->code]);
                }
                $items[] = ['seq' => $seq, 'error' => ['code' => $value->code, 'message' => $value->message]];
                continue;
            }
            $items[] = ['seq' => $seq, 'json' => JsonValue::encode($value)];
        }

        return [$items, $reader instanceof XlsxReader ? $reader->warnings() : []];
    }

    private function context(Template $template, bool $publish): MapContext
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
     * Gives a job that raised a terminal state and announces it.
     *
     * @throws JobException Always.
     */
    private function fail(int $jobId, string $templateId, int $chunkIndex, Throwable $e): never
    {
        $current = $this->logs->find($jobId);
        $stats = is_array($current['stats'] ?? null) ? $current['stats'] : [];
        $cause = $e;
        if ($e instanceof ChunkFailedException) {
            $cause = $e->getPrevious() ?? $e;
            $stats = self::accumulate($stats, $e->stats());
        }
        $errors = is_array($stats['errors'] ?? null) ? array_values($stats['errors']) : [];
        if (count($errors) < ChunkedProcessor::MAX_ISSUE_ENTRIES) {
            $errors[] = 'run_failed:' . $cause->getMessage();
        }
        $stats['errors'] = $errors;
        $stats['failure'] = ['message' => $cause->getMessage(), 'type' => $cause::class, 'chunk_index' => $chunkIndex];
        $this->logs->mergeStats($jobId, $stats);
        if ('cancelled' !== (string) ($current['status'] ?? '')) {
            $this->logs->update($jobId, ['status' => 'failed', 'completed_at' => gmdate('Y-m-d H:i:s')]);
            do_action('flux_importer/import/failed', $templateId, $cause);
        }

        throw new JobException(
            'import_failed',
            'The job stopped on an error and has been marked failed; see its log',
            500,
        );
    }

    /**
     * Sums a chunk's counters into the job's totals and appends its issues.
     *
     * @param  array<string, mixed> $prior
     * @param  array<string, mixed> $chunk
     * @return array<string, mixed>
     */
    private static function accumulate(array $prior, array $chunk): array
    {
        $out = $chunk;
        foreach (['processed', 'created', 'updated', 'skipped', 'filtered', 'failed'] as $counter) {
            $out[$counter] = (int) ($prior[$counter] ?? 0) + (int) ($chunk[$counter] ?? 0);
        }
        foreach (['errors', 'warnings'] as $list) {
            $before = is_array($prior[$list] ?? null) ? $prior[$list] : [];
            $fresh = is_array($chunk[$list] ?? null) ? $chunk[$list] : [];
            $out[$list] = array_slice(array_merge($before, $fresh), 0, ChunkedProcessor::MAX_ISSUE_ENTRIES);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed> $log
     * @return array<string, mixed>
     */
    private static function view(array $log): array
    {
        $stats = is_array($log['stats'] ?? null) ? $log['stats'] : [];

        return [
            'id'          => (int) $log['id'],
            'templateId'  => (string) ($log['importer_id'] ?? ''),
            'status'      => (string) ($log['status'] ?? ''),
            'total'       => (int) ($log['total_records'] ?? 0),
            'chunks'      => (int) ($log['total_chunks'] ?? 0),
            'stats'       => $stats,
            'createdAt'   => (string) ($log['created_at'] ?? ''),
            'startedAt'   => $log['started_at'] ?? null,
            'completedAt' => $log['completed_at'] ?? null,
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
     * The stored template as plain PHP arrays, as the engine reads it. A `map` keyed 0..n may arrive as a list; read
     * it with `ValueConverters::optionMatcher`, and cast keys to strings.
     *
     * @return array<string, mixed>
     */
    private static function object(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }
}
