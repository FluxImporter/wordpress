<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\UniqueFieldResolver;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ProcessImportEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly ImporterRepository $importers,
        private readonly LogRepository $logs,
        private readonly ChunkedProcessor $processor
    ) {
    }

    public function register(): void
    {
        $this->registerRoute(
            'import/process',
            ['methods' => 'POST', 'callback' => [$this, 'handle']],
        );
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $importerId = (string) ($request->get_param('importer_id') ?? '');
        if ('' === $importerId) {
            return $this->error('missing_importer_id', 'importer_id is required', 400);
        }

        $offsetRaw = $request->get_param('resume_offset');
        if (null === $offsetRaw) {
            return $this->error('missing_offset', 'resume_offset is required', 400);
        }
        $resumeOffset = (int) $offsetRaw;
        $chunkIndex = (int) ($request->get_param('chunk_index') ?? 0);

        $importer = $this->importers->find($importerId);
        if (null === $importer) {
            return $this->error('importer_not_found', 'Importer not found', 404);
        }

        $log = $this->logs->findActiveByImporter($importerId);
        if (null === $log) {
            return $this->error('not_runnable', 'No active run for this importer', 409);
        }
        $logId = (int) $log['id'];

        $update = ['status' => 'running'];
        if ('pending' === (string) ($log['status'] ?? '')) {
            $update['started_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->logs->update($logId, $update);

        $mapping = is_array($importer['field_mapping'] ?? null) ? $importer['field_mapping'] : [];
        $resolved = UniqueFieldResolver::resolve($importer, $mapping);
        $uniqueFields = [] === $resolved ? null : $resolved;
        $legacy = (string) ($importer['unique_field'] ?? '');

        $entityType = (string) ($importer['entity_type'] ?? 'post');
        $entityHint = match ($entityType) {
            'post' => (string) ($importer['post_type'] ?? 'post'),
            'user' => '',
            'term' => (string) (
                is_array($importer['settings'] ?? null)
                    ? ($importer['settings']['taxonomy'] ?? '')
                    : ''
            ),
            default => '',
        };

        // 5th arg is the owner key for _flux_importer_id meta; currently always equals the importer id.
        $result = $this->processor->processChunk(
            $importerId,
            $chunkIndex,
            $resumeOffset,
            $mapping,
            $importerId,
            $entityType,
            $entityHint,
            $uniqueFields,
            '' === $legacy ? null : $legacy,
        );

        // mergeStats overwrites scalars; sum the per-chunk counters into prior totals
        // so a multi-chunk run reports cumulative progress, not just the last chunk.
        $priorStats = is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $accumulated = $result->stats;
        foreach (['processed', 'created', 'updated', 'skipped', 'failed'] as $counter) {
            if (! isset($priorStats[$counter]) && ! isset($result->stats[$counter])) {
                continue;
            }
            $accumulated[$counter] = (int) ($priorStats[$counter] ?? 0)
                + (int) ($result->stats[$counter] ?? 0);
        }

        // deepMerge assigns list entries by index, which positionally clobbers earlier chunks'
        // issues; concatenate so a multi-chunk run reports every issue it hit. The accumulated
        // list is always a length-superset of what is stored, so deepMerge rewrites the same
        // leading entries and appends the rest — do NOT narrow this to only the new entries.
        foreach (['errors', 'warnings'] as $list) {
            $prior = is_array($priorStats[$list] ?? null) ? $priorStats[$list] : [];
            $fresh = is_array($result->stats[$list] ?? null) ? $result->stats[$list] : [];
            if ([] === $prior && [] === $fresh) {
                continue;
            }
            $accumulated[$list] = array_slice(
                array_merge($prior, $fresh),
                0,
                ChunkedProcessor::MAX_ISSUE_ENTRIES,
            );
        }
        $this->logs->mergeStats($logId, $accumulated);
        $this->logs->updateCursor($logId, $result->nextChunkIndex, $result->resumeOffset);

        // Re-read immediately before any terminal status write below: ImportControlEndpoint
        // may have cancelled this run (and purged its queue) while this request was already
        // mid-flight, the normal case since the loop is always mid-request when a user clicks
        // Cancel. A cancelled run must stay cancelled — its own terminal write below must not
        // resurrect it as 'paused' or 'completed'. The response body is unaffected either way.
        $currentLog = $this->logs->find($logId);
        $stats = $currentLog['stats'] ?? [];
        $isCancelled = 'cancelled' === (string) ($currentLog['status'] ?? '');

        $totalChunks = (int) ($log['total_chunks'] ?? 0);

        if ('chunk_not_found' === $result->status) {
            if (! $isCancelled) {
                $this->logs->update($logId, [
                    'status'       => 'completed',
                    'completed_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            return $this->success([
                'status' => 'completed',
                'stats'  => $stats,
            ]);
        }

        if ('paused' === $result->status) {
            if (! $isCancelled) {
                $this->logs->update($logId, ['status' => 'paused']);
            }
            return $this->success([
                'status'        => 'paused',
                'reason'        => $result->reason,
                'chunk_index'   => $result->nextChunkIndex,
                'resume_offset' => $result->resumeOffset,
                'stats'         => $stats,
            ]);
        }

        if ($result->nextChunkIndex >= $totalChunks) {
            if (! $isCancelled) {
                $this->logs->update($logId, [
                    'status'       => 'completed',
                    'completed_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            return $this->success([
                'status' => 'completed',
                'stats'  => $stats,
            ]);
        }

        return $this->success([
            'status'           => 'running',
            'next_chunk_index' => $result->nextChunkIndex,
            'resume_offset'    => 0,
            'stats'            => $stats,
        ]);
    }
}
