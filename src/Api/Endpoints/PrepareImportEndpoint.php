<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Api\Services\RecordFilter;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\ImporterValidator;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ReconciliationService;
use FluxImporter\Queue\ChunkQueueInterface;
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
        private readonly ChunkQueueInterface $queue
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
        $uniqueFields = $this->resolveUniqueFields($importer, $mapping);
        $reconciliation = $this->reconciliation->reconcile(
            $importerId,
            $records,
            $uniqueFields,
            (string) ($importer['post_type'] ?? 'post'),
        );

        $this->queue->purge($importerId);
        $chunks = array_chunk($records, ChunkedProcessor::DEFAULT_CHUNK_SIZE);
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

    /**
     * @param  array<string, mixed> $importer
     * @param  array<string, mixed> $mapping
     * @return list<string>
     */
    private function resolveUniqueFields(array $importer, array $mapping): array
    {
        if (
            isset($mapping['unique_fields'])
            && is_array($mapping['unique_fields'])
            && [] !== $mapping['unique_fields']
        ) {
            return array_values(array_map('strval', $mapping['unique_fields']));
        }
        $legacy = (string) ($importer['unique_field'] ?? '');
        return '' === $legacy ? [] : [$legacy];
    }
}
