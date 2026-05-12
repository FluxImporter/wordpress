<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class TransientChunkQueue implements ChunkQueueInterface
{
    public const TTL_SECONDS = 86400;

    public function enqueue(string $importerId, int $index, array $records): void
    {
        set_transient($this->chunkKey($importerId, $index), $records, self::TTL_SECONDS);

        $count = (int) get_transient($this->countKey($importerId));
        $newCount = max($count, $index + 1);
        set_transient($this->countKey($importerId), $newCount, self::TTL_SECONDS);
    }

    public function dequeue(string $importerId, int $index): ?array
    {
        $records = get_transient($this->chunkKey($importerId, $index));
        if (false === $records || ! is_array($records)) {
            return null;
        }
        /** @var list<array<string, mixed>> $records */
        return $records;
    }

    public function purge(string $importerId): void
    {
        $count = $this->count($importerId);
        for ($i = 0; $i < $count; $i++) {
            delete_transient($this->chunkKey($importerId, $i));
        }
        delete_transient($this->countKey($importerId));
    }

    public function count(string $importerId): int
    {
        $count = get_transient($this->countKey($importerId));
        return false === $count ? 0 : (int) $count;
    }

    private function chunkKey(string $importerId, int $index): string
    {
        return sprintf('fluximporter_chunk_%s_%d', $importerId, $index);
    }

    private function countKey(string $importerId): string
    {
        return sprintf('fluximporter_chunk_count_%s', $importerId);
    }
}
