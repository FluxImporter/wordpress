<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Core\Exceptions\ChunkFailedException;
use FluxImporter\Queue\ChunkQueueInterface;
use Throwable;

// processChunk() full @param contract vs native types.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ChunkedProcessor
{
    public const DEFAULT_CHUNK_SIZE = 50;

    public const CACHE_CLEAR_INTERVAL = 10;

    /** Maximum error/warning strings retained per run before further issues are dropped. */
    public const MAX_ISSUE_ENTRIES = 100;

    public function __construct(
        private readonly ChunkQueueInterface $queue,
        private readonly ImportEngine $engine,
        private readonly ImportBudget $budget
    ) {
    }

    /**
     * @param  array<string, mixed> $mapping
     * @param  string               $ownerKey
     * @param  string               $entityType
     * @param  string               $entityHint
     * @param  list<string>|null    $uniqueFields
     * @throws ChunkFailedException When a record raises, carrying the figures banked until then.
     */
    public function processChunk(
        string $importerId,
        int $chunkIndex,
        int $resumeOffset,
        array $mapping,
        string $ownerKey,
        string $entityType = 'post',
        string $entityHint = 'post',
        ?array $uniqueFields = null,
        ?string $legacyUniqueField = null
    ): ChunkResult {
        $records = $this->queue->dequeue($importerId, $chunkIndex);
        if (null === $records) {
            return ChunkResult::chunkNotFound($chunkIndex);
        }

        $this->budget->start();
        $stats = $this->emptyStats();

        // Wrapped as a whole rather than per record: whatever raises — a destination write,
        // the engine, or one of the per-record listeners below — the figures banked up to that
        // point describe records that really did land, and they die on the stack with the
        // throwable unless they travel out with it. ProcessImportEndpoint merges them into the
        // row before writing `failed`, so the summary cannot claim a run did nothing while its
        // records sit in the database. Nothing is swallowed: the cause is the wrapper's
        // previous, and the endpoint fires `import/failed` with that rather than the wrapper.
        // The paused return below is a return, not a throw, so it passes through untouched.
        $total = count($records);
        try {
            for ($i = $resumeOffset; $i < $total; ++$i) {
                $result = $this->engine->import(
                    $records[$i],
                    $mapping,
                    $ownerKey,
                    $entityType,
                    $entityHint,
                    $uniqueFields,
                    $legacyUniqueField,
                );
                $this->recordResult($stats, $result);

                // §19.4 freezes these three names, their argument order and their firing rule:
                // exactly one per record, matching its outcome, never for a failed one. They
                // fire here rather than from recordResult() because that method only tallies
                // stats -- it never sees the raw record or the mapping a listener needs. A
                // skipped ImportResult never carries a postId (nothing was written or looked
                // up), so it announces 0, the same "no such post" sentinel WordPress itself
                // uses (post id 0 is never a real post), rather than making postId nullable
                // for one of three actions that otherwise always carries a real id.
                $record = $records[$i];
                match ($result->status) {
                    'created' => do_action('flux_importer/import/record_created', $result->postId, $record, $mapping),
                    'updated' => do_action('flux_importer/import/record_updated', $result->postId, $record, $mapping),
                    'skipped' => do_action(
                        'flux_importer/import/record_skipped',
                        $result->postId ?? 0,
                        $record,
                        $mapping,
                    ),
                    default   => null,
                };

                $nextOffset = $i + 1;
                if (0 === ($nextOffset - $resumeOffset) % self::CACHE_CLEAR_INTERVAL) {
                    if (function_exists('wp_cache_flush_runtime')) {
                        wp_cache_flush_runtime();
                    }
                }

                if ($nextOffset >= $total) {
                    break;
                }
                if ($this->budget->exhausted()) {
                    return ChunkResult::paused($chunkIndex, $nextOffset, $this->budget->reason(), $stats);
                }
            }
        } catch (Throwable $e) {
            throw new ChunkFailedException($stats, $e);
        }

        return ChunkResult::completed($chunkIndex + 1, $stats);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyStats(): array
    {
        return [
            'processed' => 0,
            'created'   => 0,
            'updated'   => 0,
            'skipped'   => 0,
            'failed'    => 0,
            'errors'    => [],
            'warnings'  => [],
        ];
    }

    /**
     * @param array<string, mixed> $stats
     */
    private function recordResult(array &$stats, ImportResult $result): void
    {
        ++$stats['processed'];
        match ($result->status) {
            'created' => ++$stats['created'],
            'updated' => ++$stats['updated'],
            'skipped' => ++$stats['skipped'],
            'failed'  => ++$stats['failed'],
            default   => null,
        };

        if ('failed' === $result->status && null !== $result->error) {
            /** @var list<string> $errors */
            $errors = $stats['errors'];
            if (count($errors) < self::MAX_ISSUE_ENTRIES) {
                $errors[] = $result->error;
                $stats['errors'] = $errors;
            }
        }
        if ([] !== $result->warnings) {
            /** @var list<string> $warnings */
            $warnings = $stats['warnings'];
            foreach ($result->warnings as $warning) {
                if (count($warnings) < self::MAX_ISSUE_ENTRIES) {
                    $warnings[] = $warning;
                }
            }
            $stats['warnings'] = $warnings;
        }
    }
}

// phpcs:enable
