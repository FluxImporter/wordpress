<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Queue\ChunkQueueInterface;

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
     * @param array<string, mixed> $mapping
     * @param string               $ownerKey
     * @param string               $entityType
     * @param string               $entityHint
     * @param list<string>|null    $uniqueFields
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

        $total = count($records);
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
