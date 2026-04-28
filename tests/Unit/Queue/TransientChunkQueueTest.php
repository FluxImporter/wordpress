<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Queue;

use FluxImporter\Queue\TransientChunkQueue;
use PHPUnit\Framework\TestCase;

final class TransientChunkQueueTest extends TestCase
{
    private TransientChunkQueue $queue;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_transients'] = [];
        $this->queue = new TransientChunkQueue();
    }

    public function test_enqueue_then_dequeue_returns_records(): void
    {
        $records = [['a' => 1], ['a' => 2]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_missing_index_returns_null(): void
    {
        self::assertNull($this->queue->dequeue('imp-1', 0));
    }

    public function test_dequeue_is_peek_not_pop(): void
    {
        $records = [['a' => 1]];
        $this->queue->enqueue('imp-1', 0, $records);
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
        self::assertSame($records, $this->queue->dequeue('imp-1', 0));
    }

    public function test_count_reads_companion_key(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->enqueue('imp-1', 2, [['a' => 3]]);
        self::assertSame(3, $this->queue->count('imp-1'));
    }

    public function test_count_zero_when_unknown_importer(): void
    {
        self::assertSame(0, $this->queue->count('unknown'));
    }

    public function test_purge_removes_all_chunks_and_count(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        $this->queue->enqueue('imp-1', 1, [['a' => 2]]);
        $this->queue->purge('imp-1');
        self::assertNull($this->queue->dequeue('imp-1', 0));
        self::assertNull($this->queue->dequeue('imp-1', 1));
        self::assertSame(0, $this->queue->count('imp-1'));
    }

    public function test_enqueue_sets_24_hour_ttl(): void
    {
        $this->queue->enqueue('imp-1', 0, [['a' => 1]]);
        self::assertSame(86400, $GLOBALS['wp_test_transients']['fluximporter_chunk_imp-1_0']['expiration']);
    }
}
