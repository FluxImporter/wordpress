<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\LogRepository;
use PHPUnit\Framework\TestCase;

final class LogRepositoryTest extends TestCase
{
    private LogRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new LogRepository($wpdb);
    }

    public function test_create_stores_log_with_importer_id(): void
    {
        $id = $this->repo->create(['importer_id' => 'uuid-1', 'status' => 'running']);
        self::assertIsInt($id);
        $row = $this->repo->find($id);
        self::assertSame('uuid-1', $row['importer_id']);
        self::assertSame('running', $row['status']);
    }

    public function test_create_encodes_stats_json(): void
    {
        $id = $this->repo->create([
            'importer_id' => 'uuid-1',
            'stats'       => ['created' => 3, 'updated' => 1],
        ]);
        $row = $this->repo->find($id);
        self::assertSame(['created' => 3, 'updated' => 1], $row['stats']);
    }

    public function test_update_patches_existing_row(): void
    {
        $id = $this->repo->create(['importer_id' => 'u', 'status' => 'pending']);
        $this->repo->update($id, ['status' => 'completed', 'total_records' => 5]);
        $row = $this->repo->find($id);
        self::assertSame('completed', $row['status']);
        self::assertSame(5, (int) $row['total_records']);
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find(9999));
    }

    public function test_find_by_importer_returns_only_matching_rows(): void
    {
        $this->repo->create(['importer_id' => 'a', 'status' => 'done']);
        $this->repo->create(['importer_id' => 'b', 'status' => 'done']);
        $this->repo->create(['importer_id' => 'a', 'status' => 'running']);
        $rows = $this->repo->findByImporter('a');
        self::assertCount(2, $rows);
    }

    public function test_delete_removes_row(): void
    {
        $id = $this->repo->create(['importer_id' => 'x']);
        self::assertTrue($this->repo->delete($id));
        self::assertNull($this->repo->find($id));
    }
}
