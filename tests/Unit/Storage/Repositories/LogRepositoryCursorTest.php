<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;
use wpdb;

final class LogRepositoryCursorTest extends TestCase
{
    private LogRepository $repo;

    private wpdb $wpdb;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->repo = new LogRepository($this->wpdb);
    }

    public function test_merge_stats_recursively_merges_into_existing_blob(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'imp-1',
            'stats'       => ['processed' => 5, 'errors' => ['e1']],
        ]);
        self::assertTrue($this->repo->mergeStats($id, ['processed' => 8, 'errors' => ['e1', 'e2']]));
        $row = $this->repo->find($id);
        self::assertSame(8, $row['stats']['processed']);
        self::assertSame(['e1', 'e2'], $row['stats']['errors']);
    }

    public function test_merge_stats_returns_false_for_unknown_id(): void
    {
        self::assertFalse($this->repo->mergeStats(999, ['processed' => 1]));
    }

    public function test_update_cursor_writes_chunk_index_and_offset_into_stats(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'imp-1',
            'stats'       => ['processed' => 0],
        ]);
        self::assertTrue($this->repo->updateCursor($id, 3, 17));
        $row = $this->repo->find($id);
        self::assertSame(3, $row['stats']['cursor']['chunk_index']);
        self::assertSame(17, $row['stats']['cursor']['resume_offset']);
        self::assertSame(0, $row['stats']['processed']);
    }

    public function test_find_active_by_importer_returns_first_active_log(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $running = $this->repo->create(['importer_id' => 'imp-1', 'status' => 'running']);
        $row = $this->repo->findActiveByImporter('imp-1');
        self::assertNotNull($row);
        self::assertSame($running, (int) $row['id']);
    }

    public function test_find_active_by_importer_returns_null_when_no_active_log(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'completed']);
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'cancelled']);
        self::assertNull($this->repo->findActiveByImporter('imp-1'));
    }

    public function test_find_active_by_importer_recognises_pending_running_paused(): void
    {
        $this->repo->create(['importer_id' => 'imp-1', 'status' => 'paused']);
        $row = $this->repo->findActiveByImporter('imp-1');
        self::assertNotNull($row);
        self::assertSame('paused', $row['status']);
    }
}
