<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\ChunkFailedException;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\UniqueFieldResolver;
use FluxImporter\Storage\Repositories\ImporterRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use Throwable;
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

        // Nothing underneath processChunk() is written to throw, but plenty can: a destination
        // write, a source the engine touches, and — since this slice — any third-party
        // listener on one of the seven hooks that now fire inside a run. Uncaught, the throw
        // reaches the REST dispatcher and this row keeps `running` for ever, with no terminal
        // state and a browser polling a run that can never resolve. endRunOnThrowable() gives
        // it an ending instead.
        try {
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
        } catch (Throwable $e) {
            return $this->endRunOnThrowable($logId, $importerId, $chunkIndex, $e);
        }

        $priorStats = is_array($log['stats'] ?? null) ? $log['stats'] : [];
        $accumulated = $this->accumulate($priorStats, $result->stats);
        $this->logs->mergeStats($logId, $accumulated);
        $this->logs->updateCursor($logId, $result->nextChunkIndex, $result->resumeOffset);

        // §19.4: `(string $importerId, int $chunkIndex, array $results)`. Fired below the two
        // writes above rather than beside the processChunk() call, so a listener that re-reads
        // the log row during the announcement finds the run's accumulated figures already
        // persisted rather than the ones this chunk superseded. $chunkIndex is the chunk that
        // finished, not the next one. Only a chunk that genuinely ran announces itself:
        // `paused` means the budget stopped it part way, and `chunk_not_found` means there
        // was no chunk at all.
        //
        // The figures announced are the run's ACCUMULATED ones, not this request's
        // $result->stats. A per-chunk delta reads more congruous beside a chunk index, and was
        // tried, but it is wrong on the one path chunking exists to serve: ChunkedProcessor
        // resets its counter per call and loops from $resumeOffset, so a chunk split across
        // several requests has each request counting only its own slice, and only the request
        // that finishes the chunk announces. The delta would report that last slice as though
        // it were the chunk, and a listener accumulating it would silently undercount. A true
        // per-chunk figure would need a snapshot persisted across requests — real machinery in
        // a hot path, for a hook whose job is progress reporting. See spec §3.6.
        //
        // Guarded by the same handler as the chunk itself, because this announcement is
        // third-party code running at the one point in the request where the run has advanced
        // but reached no terminal state: a listener raising here would strand the row on
        // `running` exactly as an unguarded destination did. The completion announcements
        // below need no such guard — they fire after their terminal write, so a throw there
        // costs the response but leaves a run that has already resolved.
        if ('completed' === $result->status) {
            try {
                do_action('flux_importer/import/chunk_completed', $importerId, $chunkIndex, $accumulated);
            } catch (Throwable $e) {
                return $this->endRunOnThrowable($logId, $importerId, $chunkIndex, $e);
            }
        }

        // Re-read immediately before any terminal status write below: ImportControlEndpoint
        // may have cancelled this run (and purged its queue) while this request was already
        // mid-flight, the normal case since the loop is always mid-request when a user clicks
        // Cancel. A cancelled run must stay cancelled — its own terminal write below must not
        // resurrect it as 'paused' or 'completed'. The response body is unaffected either way.
        $currentLog = $this->logs->find($logId);
        $stats = $currentLog['stats'] ?? [];
        $isCancelled = 'cancelled' === (string) ($currentLog['status'] ?? '');

        // §19.4 freezes `array $stats`, and a row whose stats JSON failed to decode leaves a
        // raw string in $stats, which would be a TypeError for a listener that typed its
        // parameter. The response body keeps the raw value it has always carried.
        $announcedStats = is_array($stats) ? $stats : [];

        $totalChunks = (int) ($log['total_chunks'] ?? 0);

        if ('chunk_not_found' === $result->status) {
            if (! $isCancelled) {
                $this->logs->update($logId, [
                    'status'       => 'completed',
                    'completed_at' => gmdate('Y-m-d H:i:s'),
                ]);
                // Inside the cancel guard and after the terminal write: a run the user
                // cancelled did not complete, and a listener inspecting the row must see the
                // state it will keep. §19.4: `(string $importerId, array $stats)`.
                do_action('flux_importer/import/completed', $importerId, $announcedStats);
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
                // The run's other completion path — a last chunk landing exactly on its
                // boundary. One request takes one branch, and a further call finds no active
                // run, so a run announces its completion exactly once.
                do_action('flux_importer/import/completed', $importerId, $announcedStats);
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

    /**
     * Sums a chunk's counters into the run's prior totals and concatenates its issue lists.
     *
     * Shared by the happy path and the failure path, which must account for a chunk's work
     * the same way: a chunk that died part way still wrote the records it got through.
     *
     * @param  array<string, mixed> $priorStats Figures already banked on the log row.
     * @param  array<string, mixed> $chunkStats Figures this chunk produced.
     * @return array<string, mixed>
     */
    private function accumulate(array $priorStats, array $chunkStats): array
    {
        // mergeStats overwrites scalars; sum the per-chunk counters into prior totals
        // so a multi-chunk run reports cumulative progress, not just the last chunk.
        $accumulated = $chunkStats;
        foreach (['processed', 'created', 'updated', 'skipped', 'failed'] as $counter) {
            if (! isset($priorStats[$counter]) && ! isset($chunkStats[$counter])) {
                continue;
            }
            $accumulated[$counter] = (int) ($priorStats[$counter] ?? 0)
                + (int) ($chunkStats[$counter] ?? 0);
        }

        // deepMerge assigns list entries by index, which positionally clobbers earlier chunks'
        // issues; concatenate so a multi-chunk run reports every issue it hit. The accumulated
        // list is always a length-superset of what is stored, so deepMerge rewrites the same
        // leading entries and appends the rest — do NOT narrow this to only the new entries.
        foreach (['errors', 'warnings'] as $list) {
            $prior = is_array($priorStats[$list] ?? null) ? $priorStats[$list] : [];
            $fresh = is_array($chunkStats[$list] ?? null) ? $chunkStats[$list] : [];
            if ([] === $prior && [] === $fresh) {
                continue;
            }
            $accumulated[$list] = array_slice(
                array_merge($prior, $fresh),
                0,
                ChunkedProcessor::MAX_ISSUE_ENTRIES,
            );
        }

        return $accumulated;
    }

    /**
     * Gives a run that raised mid-chunk a terminal state, then announces it.
     *
     * @param int       $logId      Log row of the run that threw.
     * @param string    $importerId Importer the run belongs to.
     * @param int       $chunkIndex Chunk being processed when the throwable surfaced.
     * @param Throwable $e          The throwable that ended the run.
     */
    private function endRunOnThrowable(int $logId, string $importerId, int $chunkIndex, Throwable $e): WP_Error
    {
        // Re-read for the same reason the happy path does: ImportControlEndpoint may have
        // cancelled this run while the request was mid-flight, and a cancelled run stays
        // cancelled — that is the user's own decision, and `cancelled` is terminal too, so
        // the stuck-row defect is closed either way. The cause is still recorded below.
        $current = $this->logs->find($logId);
        $stats = is_array($current['stats'] ?? null) ? $current['stats'] : [];

        // A chunk that died part way had usually already written records: its destination
        // committed them before the one that raised, and those posts are in the database
        // whatever the row says next. ChunkFailedException carries the figures banked up to
        // the throw, and they are accounted for exactly as a surviving chunk's would be, so
        // the terminal row reports what actually landed rather than reporting nothing. The
        // wrapper itself is plumbing: everything below describes $cause, the throwable that
        // really ended the run, which is also what the frozen action signature promises.
        $cause = $e;
        if ($e instanceof ChunkFailedException) {
            $cause = $e->getPrevious() ?? $e;
            $stats = $this->accumulate($stats, $e->stats());
        }

        $prior = $stats['errors'] ?? null;
        $errors = is_array($prior) ? array_values($prior) : [];
        if (count($errors) < ChunkedProcessor::MAX_ISSUE_ENTRIES) {
            $errors[] = 'run_failed:' . $cause->getMessage();
        }

        // The real cause belongs here, in the run's own row, and not in the response: an
        // exception message routinely carries an absolute server path (FilesystemReader's
        // reads "Unable to read file: /absolute/path"), which is exactly what the source-read
        // endpoints already refuse to echo back. `failure` is the authoritative record and
        // survives the per-run cap that `errors` is subject to.
        $patch = $stats;
        $patch['errors'] = $errors;
        $patch['failure'] = [
            'message'     => $cause->getMessage(),
            'type'        => $cause::class,
            'chunk_index' => $chunkIndex,
        ];
        $this->logs->mergeStats($logId, $patch);

        if ('cancelled' !== (string) ($current['status'] ?? '')) {
            $this->logs->update($logId, [
                'status'       => 'failed',
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            // After the terminal write, so a listener inspecting the row reads `failed`
            // rather than a value about to change. §19.4: `(string $importerId, \Throwable $e)`.
            do_action('flux_importer/import/failed', $importerId, $cause);
        }

        return $this->error(
            'import_failed',
            'The import run stopped on an error and has been marked failed. See the run log for details.',
            500,
        );
    }
}
