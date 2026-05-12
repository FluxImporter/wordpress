<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

interface ChunkQueueInterface
{
    /**
     * Store a chunk of records under the given importer/index.
     *
     * @param string                     $importerId Importer UUID owning the chunk.
     * @param int                        $index      Zero-based chunk index.
     * @param list<array<string, mixed>> $records    Records to enqueue.
     */
    public function enqueue(string $importerId, int $index, array $records): void;

    /**
     * Peek (do not remove) the chunk at the given index.
     *
     * @param  string $importerId Importer UUID owning the chunk.
     * @param  int    $index      Zero-based chunk index.
     * @return list<array<string, mixed>>|null Records, or null if the chunk does not exist.
     */
    public function dequeue(string $importerId, int $index): ?array;

    /**
     * Remove every chunk and the companion counter for the importer.
     *
     * @param string $importerId Importer UUID whose chunks should be deleted.
     */
    public function purge(string $importerId): void;

    /**
     * Return the number of chunks currently tracked for the importer.
     *
     * @param  string $importerId Importer UUID to query.
     * @return int    Total chunks enqueued (0 when none).
     */
    public function count(string $importerId): int;
}
