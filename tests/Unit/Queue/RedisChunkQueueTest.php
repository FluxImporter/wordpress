<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\RedisChunkQueue;
use FluxImporter\Tests\Support\FakeRedis;
use PHPUnit\Framework\TestCase;

final class RedisChunkQueueTest extends TestCase
{
    private FakeRedis $redis;
    private RedisChunkQueue $queue;

    protected function setUp(): void
    {
        $this->redis = new FakeRedis();
        $this->queue = new RedisChunkQueue($this->redis);
    }

    public function test_enqueue_writes_json_payload_with_24h_ttl(): void
    {
        $records = [['a' => 1]];
        $this->queue->enqueue('imp-1', 0, $records);
        $key = 'fluximporter_chunk_imp-1_0';
        self::assertSame(json_encode($records), $this->redis->store[$key]);
        self::assertSame(86400, $this->redis->expirations[$key]);
    }

    public function test_dequeue_decodes_json_payload(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_returns_null_for_missing_chunk(): void
    {
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_count_reads_companion_key(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        self::assertSame(2, $this->queue->count('imp-1'));
    }

    public function test_purge_removes_all_keys_for_importer(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->enqueue('imp-2', 0, [['b' => 1]]);
        $this->queue->purge('imp-1');
        self::assertNull($this->queue->dequeue('imp-1', 0));
        self::assertNull($this->queue->dequeue('imp-1', 1));
        self::assertSame(0, $this->queue->count('imp-1'));
        self::assertNotNull($this->queue->dequeue('imp-2', 0));
    }
}
