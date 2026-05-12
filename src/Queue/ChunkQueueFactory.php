<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

final class ChunkQueueFactory
{
    /**
     * @param string|null               $envHost        When null, `FLUXIMPORTER_REDIS_HOST` is read at runtime.
     * @param (callable(): object)|null $redisFactory Injected for tests; when null, ext-redis is used if present.
     */
    public function __construct(
        private readonly ?string $envHost = null,
        private readonly mixed $redisFactory = null
    ) {
    }

    public function create(): ChunkQueueInterface
    {
        $host = $this->envHost
            ?? (defined('FLUXIMPORTER_REDIS_HOST') ? (string) constant('FLUXIMPORTER_REDIS_HOST') : null);
        if (null === $host || '' === $host) {
            return new TransientChunkQueue();
        }

        try {
            /** @var (callable(): object)|null $redisFactory */
            $redisFactory = $this->redisFactory ?? $this->defaultRedisFactory($host);
            if (null === $redisFactory) {
                return new TransientChunkQueue();
            }
            $redis = $redisFactory();
            // @phpstan-ignore-next-line method.notFound
            if (true !== $redis->ping()) {
                return new TransientChunkQueue();
            }

            return new RedisChunkQueue($redis);
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- boot-time fallback notice per design spec
            error_log('[FluxImporter] Redis queue unavailable, falling back to transients: ' . $e->getMessage());

            return new TransientChunkQueue();
        }
    }

    /**
     * @return (callable(): object)|null
     */
    private function defaultRedisFactory(string $host): ?callable
    {
        if (! class_exists(\Redis::class)) {
            return null;
        }

        return static function () use ($host): object {
            $client = new \Redis();
            $client->connect($host, 6379, 1.0);

            return $client;
        };
    }
}
