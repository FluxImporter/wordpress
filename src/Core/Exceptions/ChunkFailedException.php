<?php

declare(strict_types=1);

namespace FluxImporter\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Carries a chunk's partial figures out with the throwable that ended it.
 *
 * A chunk that dies part way has usually already written records: its destination committed
 * them before the one that raised. Those writes are real, so the log row must not report that
 * the run did nothing — an administrator reading the summary would be told the opposite of
 * what the database holds. A throwable alone cannot say what landed, so `ChunkedProcessor`
 * wraps it in this, and the endpoint's terminal write merges `stats()` before recording
 * `failed`.
 *
 * It is plumbing between those two classes and never reaches a listener: the endpoint fires
 * `flux_importer/import/failed` with `getPrevious()`, the throwable that actually ended the
 * run, because that is what the frozen signature promises.
 */
final class ChunkFailedException extends RuntimeException
{
    /**
     * @param array<string, mixed> $stats Figures the chunk accumulated before it raised.
     * @param Throwable            $cause The throwable that actually ended the chunk.
     */
    public function __construct(private readonly array $stats, Throwable $cause)
    {
        parent::__construct($cause->getMessage(), 0, $cause);
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        return $this->stats;
    }
}
