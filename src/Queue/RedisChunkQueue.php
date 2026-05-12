<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class RedisChunkQueue implements ChunkQueueInterface
{
    public const TTL_SECONDS = 86400;

    /**
     * The redis connection. Typed as `object` because `\Redis` is optional
     * (only present when the ext-redis extension is installed); the factory
     * is responsible for handing in a real instance or a `\Redis`-shaped fake.
     */
    public function __construct(private readonly object $redis)
    {
    }

    public function enqueue(string $importerId, int $index, array $records): void
    {
        $payload = (string) wp_json_encode($records);
        // @phpstan-ignore-next-line method.notFound -- $redis is duck-typed to \Redis
        $this->redis->setex($this->chunkKey($importerId, $index), self::TTL_SECONDS, $payload);

        $countKey = $this->countKey($importerId);
        // @phpstan-ignore-next-line method.notFound
        $current = (int) ($this->redis->get($countKey) ?: 0);
        $next = max($current, $index + 1);
        // @phpstan-ignore-next-line method.notFound
        $this->redis->setex($countKey, self::TTL_SECONDS, (string) $next);
    }

    public function dequeue(string $importerId, int $index): ?array
    {
        // @phpstan-ignore-next-line method.notFound
        $payload = $this->redis->get($this->chunkKey($importerId, $index));
        if (false === $payload || ! is_string($payload)) {
            return null;
        }
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            return null;
        }
        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    public function purge(string $importerId): void
    {
        // @phpstan-ignore-next-line method.notFound
        $keys = $this->redis->keys(sprintf('fluximporter_chunk_%s_*', $importerId));
        if (is_array($keys) && [] !== $keys) {
            // @phpstan-ignore-next-line method.notFound
            $this->redis->del($keys);
        }
        // @phpstan-ignore-next-line method.notFound
        $this->redis->del($this->countKey($importerId));
    }

    public function count(string $importerId): int
    {
        // @phpstan-ignore-next-line method.notFound
        $value = $this->redis->get($this->countKey($importerId));
        if (false === $value || ! is_string($value)) {
            return 0;
        }
        return (int) $value;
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
