<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\ReconciliationResult;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Importer\UniqueFieldResolver;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Storage\FileResolver;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class PrepareImportEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs,
        private readonly SourceFactory $factory,
        private readonly FileResolver $resolver,
        private readonly ImporterValidator $validator,
        private readonly RecordFilter $filter,
        private readonly ReconciliationService $reconciliation,
        private readonly ChunkQueueInterface $queue,
        private readonly SettingsStore $settings
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/prepare/(?P<id>[a-z0-9-]+)',
            ['methods' => 'POST', 'callback' => [$this, 'handle']],
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) $request->get_param('id');
        $importer = $this->importers->find($importerId);
        if (null === $importer) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        if ('published' !== (string) ($importer['status'] ?? '')) {
            return $this->error('not_publishable', 'Importer must be published before running', 400);
        }

        if (null !== $this->logs->findActiveByImporter($importerId)) {
            return $this->error('run_in_progress', 'A run is already pending, running, or paused', 409);
        }

        // resolve() returns a config carrying a `path` untouched — that short-circuit is what
        // made a client-supplied path dangerous everywhere else — and the status check above is
        // the only gate this route has. A row published before a path was refused at the write
        // keeps that status and never passes back through ImportersEndpoint's publish guard, so
        // without this it would still run and import the named file as site content. The check
        // is on the raw stored value, before the is_array() narrowing below, so a config held as
        // a JSON string is caught in that shape too. Nothing legitimate is refused: the wizard
        // stores `file_id`, and resolve() produces a path at read time and never persists it.
        if ($this->resolver->namesAFilePath($importer['source_config'] ?? null)) {
            return $this->error(
                'source_path_not_allowed',
                'This importer stores a server file path, which is no longer accepted. Re-upload the file on '
                . 'the source step and save the importer again.',
                422,
            );
        }

        $sourceConfig = is_array($importer['source_config'] ?? null) ? $importer['source_config'] : [];
        try {
            $resolvedConfig = $this->resolver->resolve($sourceConfig);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        }

        $resolvedImporter = $importer;
        $resolvedImporter['source_config'] = $resolvedConfig;
        $errors = $this->validator->validateForPublish($resolvedImporter);
        if ([] !== $errors) {
            return $this->error('invalid_importer', 'Importer failed validation', 422, ['errors' => $errors]);
        }

        try {
            $source = $this->factory->create((string) $importer['source_type'], $resolvedConfig);
        } catch (SourceFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        }

        try {
            $records = $source->fetch();
        } catch (Throwable $e) {
            return $this->error('source_fetch_failed', $e->getMessage(), 502);
        }

        $mapping = is_array($importer['field_mapping'] ?? null) ? $importer['field_mapping'] : [];
        if (
            isset($mapping['filters'])
            && is_array($mapping['filters'])
            && array_is_list($mapping['filters'])
        ) {
            $logic = (string) ($mapping['filter_logic'] ?? 'AND');
            /** @var list<array<string, mixed>> $filters */
            $filters = $mapping['filters'];
            /** @var list<array<string, mixed>> $records */
            $records = $this->filter->apply($records, $filters, $logic);
        }

        /** @var list<array<string, mixed>> $records */
        $uniqueFields = UniqueFieldResolver::resolve($importer, $mapping);
        $entityType = (string) ($importer['entity_type'] ?? 'post');
        if ('post' === $entityType && $this->settings->reconciliationEnabled()) {
            $reconciliation = $this->reconciliation->reconcile(
                $importerId,
                $records,
                $uniqueFields,
                (string) ($importer['post_type'] ?? 'post'),
            );
        } else {
            $reconciliation = new ReconciliationResult(0, 0, []);
        }

        $this->queue->purge($importerId);
        $chunks = array_chunk($records, $this->settings->chunkSize());
        foreach ($chunks as $i => $chunk) {
            /** @var list<array<string, mixed>> $chunk */
            $this->queue->enqueue($importerId, $i, $chunk);
        }

        $logId = $this->logs->create([
            'importer_id'   => $importerId,
            'status'        => 'pending',
            'total_records' => count($records),
            'total_chunks'  => count($chunks),
            'stats'         => [
                'cursor'         => ['chunk_index' => 0, 'resume_offset' => 0],
                'reconciliation' => [
                    'removed'  => $reconciliation->removed,
                    'restored' => $reconciliation->restored,
                ],
                'processed' => 0,
                'created'   => 0,
                'updated'   => 0,
                'skipped'   => 0,
                'failed'    => 0,
                'errors'    => [],
                'warnings'  => [],
            ],
        ]);

        // §19.4 freezes this as `(string $importerId, array $config)`. It fires here because
        // the log row is where a run's identity first exists — before this line there is a
        // validated importer but no run, so there would be nothing for a listener to look up.
        // The config announced is the importer's STORED source config, not $resolvedConfig:
        // resolve() adds an absolute server path for a file-backed source, and a run
        // announcement is no place to hand one out. Everything a listener needs to resolve
        // the file itself (the `file_id`) is in the stored config anyway.
        //
        // Guarded because this is the first third-party code to run against a live run, and
        // it runs between the row's creation and this response. Unguarded, a listener that
        // raises leaves the row on `pending`, which findActiveByImporter() counts as active —
        // so every later attempt to run this importer is refused as `run_in_progress` and the
        // importer is wedged behind a run that never started. §19.4 names the prepare endpoint
        // as a lifecycle firing site, so a run that dies here ends the same way one that dies
        // mid-chunk does: a terminal row, the cause in its stats, then the announcement.
        try {
            do_action('flux_importer/import/started', $importerId, $sourceConfig);
        } catch (Throwable $e) {
            $this->logs->mergeStats($logId, [
                'errors'  => ['run_failed:' . $e->getMessage()],
                'failure' => [
                    'message'     => $e->getMessage(),
                    'type'        => $e::class,
                    'chunk_index' => null,
                ],
            ]);
            $this->logs->update($logId, [
                'status'       => 'failed',
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            do_action('flux_importer/import/failed', $importerId, $e);

            // Fixed message, for the reason every source-read failure here uses one: an
            // exception's text routinely carries an absolute server path. The cause is in
            // the row's stats above.
            return $this->error(
                'import_failed',
                'The import run stopped on an error and has been marked failed. See the run log for details.',
                500,
            );
        }

        return $this->success([
            'log_id'         => $logId,
            'total_records'  => count($records),
            'total_chunks'   => count($chunks),
            'reconciliation' => [
                'removed'  => $reconciliation->removed,
                'restored' => $reconciliation->restored,
            ],
        ]);
    }
}
