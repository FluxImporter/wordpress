<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

// Union status + stats shape; Squiz/Slevomat conflict on promoted @param list.
// phpcs:disable Squiz.Commenting.FunctionComment.ParamNameNoMatch,Squiz.Commenting.FunctionComment.SpacingAfterParamType,SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation

final class ChunkResult
{
    /**
     * @param 'completed'|'paused'|'chunk_not_found' $status
     * @param int                                      $nextChunkIndex
     * @param int                                      $resumeOffset
     * @param array<string, mixed>                     $stats
     * @param string|null                              $reason
     */
    public function __construct(
        public readonly string $status,
        public readonly int $nextChunkIndex,
        public readonly int $resumeOffset,
        public readonly array $stats,
        public readonly ?string $reason = null
    ) {
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function completed(int $nextChunkIndex, array $stats): self
    {
        return new self('completed', $nextChunkIndex, 0, $stats);
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function paused(int $chunkIndex, int $resumeOffset, string $reason, array $stats): self
    {
        return new self('paused', $chunkIndex, $resumeOffset, $stats, $reason);
    }

    public static function chunkNotFound(int $chunkIndex): self
    {
        return new self('chunk_not_found', $chunkIndex, 0, []);
    }
}

// phpcs:enable
