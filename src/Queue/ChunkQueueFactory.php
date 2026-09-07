<?php

declare(strict_types=1);

namespace FluxImporter\Queue;

use FluxImporter\Settings\SettingsStore;

final class ChunkQueueFactory
{
    /**
     * @param SettingsStore $settings     Source of the Redis host, port and password; wp-config
     *                                    constants are already applied by the store.
     * @param mixed         $redisFactory `callable(array{host: string, port: int, password: string}): object`,
     *                                    injected for tests; when null, ext-redis is used if present.
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly mixed $redisFactory = null
    ) {
    }

    public function create(): ChunkQueueInterface
    {
        $config = $this->settings->redis();
        if ('' === $config['host']) {
            return new TransientChunkQueue();
        }

        try {
            /** @var (callable(array{host: string, port: int, password: string}): object)|null $redisFactory */
            $redisFactory = $this->redisFactory ?? $this->defaultRedisFactory();
            if (null === $redisFactory) {
                return new TransientChunkQueue();
            }
            $redis = $redisFactory($config);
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
     * @return (callable(array{host: string, port: int, password: string}): object)|null
     */
    private function defaultRedisFactory(): ?callable
    {
        if (! class_exists(\Redis::class)) {
            return null;
        }

        /** @param array{host: string, port: int, password: string} $config */
        return static function (array $config): object {
            $client = new \Redis();
            $client->connect($config['host'], $config['port'], 1.0);
            if ('' !== $config['password']) {
                $client->auth($config['password']);
            }

            return $client;
        };
    }
}
