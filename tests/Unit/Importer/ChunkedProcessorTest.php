<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Importer;

use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportEngine;
use FluxImporter\Importer\MappingTransforms;
use FluxImporter\Queue\TransientChunkQueue;
use PHPUnit\Framework\TestCase;

final class ChunkedProcessorTest extends TestCase
{
    private TransientChunkQueue $queue;

    private ChunkedProcessor $processor;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_posts'] = [];
        $GLOBALS['wp_test_postmeta'] = [];
        $GLOBALS['wp_test_terms'] = [];
        $GLOBALS['wp_test_users'] = [];
        $GLOBALS['wp_test_post_id_seq'] = 0;
        $GLOBALS['wp_test_transients'] = [];
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_cache_flushes'] = 0;
        DestinationRegistry::reset();

        $this->queue = new TransientChunkQueue();
        $this->processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            $this->budget(),
        );
    }

    private function budget(bool $exhausted = false): ImportBudget
    {
        $now = 1000.0;

        return new ImportBudget(
            now: static function () use (&$now, $exhausted): float {
                $now += $exhausted ? 100.0 : 0.001;

                return $now;
            },
            mem: static fn (): int => 1024,
            memoryLimitBytes: 1024 * 1024,
        );
    }

    public function test_processes_full_chunk_in_one_call(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1',
            0,
            0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('completed', $result->status);
        self::assertSame(1, $result->nextChunkIndex);
        self::assertSame(0, $result->resumeOffset);
        self::assertSame(3, $result->stats['processed']);
        self::assertSame(3, $result->stats['created']);
    }

    public function test_returns_chunk_not_found_for_missing_index(): void
    {
        $result = $this->processor->processChunk(
            'imp-1',
            0,
            0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );
        self::assertSame('chunk_not_found', $result->status);
    }

    public function test_pauses_mid_chunk_when_budget_exhausted(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $processor = new ChunkedProcessor(
            $this->queue,
            new ImportEngine(new MappingTransforms(), new DestinationFactory(DestinationRegistry::getInstance())),
            $this->budget(exhausted: true),
        );
        $result = $processor->processChunk(
            'imp-1',
            0,
            0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );

        self::assertSame('paused', $result->status);
        self::assertSame(0, $result->nextChunkIndex);
        self::assertSame(1, $result->resumeOffset, 'first record processed before pause');
        self::assertSame('time', $result->reason);
        self::assertSame(1, $result->stats['processed']);
    }

    public function test_resume_from_offset_skips_processed_records(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'B', 'sku' => 'b1'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1',
            0,
            2,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );
        self::assertSame('completed', $result->status);
        self::assertSame(1, $result->stats['processed']);
        self::assertSame(1, $result->stats['created']);
    }

    public function test_failed_records_dont_break_chunk_completion(): void
    {
        $records = [
            ['name' => 'A', 'sku' => 'a1'],
            ['name' => 'no-sku'],
            ['name' => 'C', 'sku' => 'c1'],
        ];
        $this->queue->enqueue('imp-1', 0, $records);

        $result = $this->processor->processChunk(
            'imp-1',
            0,
            0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );
        self::assertSame('completed', $result->status);
        self::assertSame(3, $result->stats['processed']);
        self::assertSame(2, $result->stats['created']);
        self::assertSame(1, $result->stats['failed']);
    }

    public function test_cache_flush_runtime_called_every_ten_records(): void
    {
        $records = [];
        for ($i = 1; $i <= 25; ++$i) {
            $records[] = ['name' => "R{$i}", 'sku' => "s{$i}"];
        }
        $this->queue->enqueue('imp-1', 0, $records);
        $this->processor->processChunk(
            'imp-1',
            0,
            0,
            ['title_source' => 'name', 'sku' => 'meta_sku'],
            'imp-1',
            'post',
            'post',
            ['sku'],
        );
        self::assertSame(2, $GLOBALS['wp_test_cache_flushes']);
    }

    public function test_processChunk_passes_entity_type_and_hint_to_engine(): void
    {
        DestinationRegistry::reset();
        $factory = new DestinationFactory(DestinationRegistry::getInstance());
        $engine = new ImportEngine(new MappingTransforms(), $factory);
        $queue = new TransientChunkQueue();
        $queue->enqueue('imp-u', 0, [['name' => 'Alice', 'login' => 'alice', 'login_id' => 'alice', 'email' => 'a@example.com']]);

        $processor = new ChunkedProcessor(
            $queue,
            $engine,
            new ImportBudget(memoryLimitBytes: 1024 * 1024 * 1024),
        );

        $result = $processor->processChunk(
            importerId: 'imp-u',
            chunkIndex: 0,
            resumeOffset: 0,
            mapping: [
                'title_source' => 'name',
                'login'        => 'user_login',
                'login_id'     => 'meta_login_id',
                'email'        => 'user_email',
                'unique_field' => 'login_id',
            ],
            ownerKey: 'imp-u',
            entityType: 'user',
            entityHint: '',
            uniqueFields: null,
            legacyUniqueField: 'login_id',
        );

        self::assertSame('completed', $result->status);
        self::assertCount(1, $GLOBALS['wp_test_users']);
    }
}
