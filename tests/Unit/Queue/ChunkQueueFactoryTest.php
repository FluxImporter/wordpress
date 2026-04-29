<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\ChunkQueueFactory;
use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class ChunkQueueFactoryTest extends TestCase
{
    public function test_returns_transient_queue_when_redis_env_var_missing(): void
    {
        $factory = new ChunkQueueFactory(envHost: null, redisFactory: null);
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_returns_redis_queue_when_env_set_and_ping_succeeds(): void
    {
        $fake = new FakeRedis();
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static fn (): object => $fake,
        );
        self::assertInstanceOf(RedisChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_ping_fails(): void
    {
        $fake = new FakeRedis();
        $fake->pingReturns = false;
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static fn (): object => $fake,
        );
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_redis_factory_throws(): void
    {
        $factory = new ChunkQueueFactory(
            envHost: 'redis.local',
            redisFactory: static function (): object {
                throw new \RuntimeException('connect failed');
            },
        );
        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }
}
