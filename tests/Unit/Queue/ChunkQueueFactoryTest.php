<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\ChunkQueueFactory;
use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Queue\TransientChunkQueue;
use FluxImporter\Settings\SettingsSchema;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class ChunkQueueFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
    }

    /**
     * @param array<string, mixed>|null $constants
     */
    private function store(?array $constants = null): SettingsStore
    {
        return new SettingsStore(new SettingsSchema(), $constants);
    }

    private function withHost(string $host): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = ['queue' => ['redis_host' => $host]];
    }

    public function test_returns_transient_queue_when_no_host_is_configured(): void
    {
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => new FakeRedis(),
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_returns_redis_queue_when_host_set_and_ping_succeeds(): void
    {
        $this->withHost('redis.local');
        $fake = new FakeRedis();
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => $fake,
        );

        self::assertInstanceOf(RedisChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_ping_fails(): void
    {
        $this->withHost('redis.local');
        $fake = new FakeRedis();
        $fake->pingReturns = false;
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static fn (array $config): object => $fake,
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_falls_back_to_transient_when_redis_factory_throws(): void
    {
        $this->withHost('redis.local');
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static function (array $config): object {
                throw new \RuntimeException('connect failed');
            },
        );

        self::assertInstanceOf(TransientChunkQueue::class, $factory->create());
    }

    public function test_passes_the_resolved_connection_to_the_redis_factory(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'queue' => ['redis_host' => 'redis.local', 'redis_port' => 6380, 'redis_password' => 'pw'],
        ];
        $seen = null;
        $factory = new ChunkQueueFactory(
            $this->store(),
            redisFactory: static function (array $config) use (&$seen): object {
                $seen = $config;
                return new FakeRedis();
            },
        );

        $factory->create();

        self::assertSame(['host' => 'redis.local', 'port' => 6380, 'password' => 'pw'], $seen);
    }

    public function test_a_constant_beats_the_stored_host(): void
    {
        $this->withHost('stored.local');
        $seen = null;
        $factory = new ChunkQueueFactory(
            $this->store(['FLUXIMPORTER_REDIS_HOST' => 'wpconfig.local']),
            redisFactory: static function (array $config) use (&$seen): object {
                $seen = $config;
                return new FakeRedis();
            },
        );

        $factory->create();

        self::assertSame('wpconfig.local', $seen['host']);
    }

    public function test_without_ext_redis_a_host_alone_still_means_transients(): void
    {
        if (class_exists(\Redis::class)) {
            self::markTestSkipped('ext-redis is installed here; the default factory would try to connect.');
        }
        $this->withHost('redis.local');

        self::assertInstanceOf(TransientChunkQueue::class, (new ChunkQueueFactory($this->store()))->create());
    }
}
