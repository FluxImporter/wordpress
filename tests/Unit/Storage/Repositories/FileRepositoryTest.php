<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\FileRepository;
use PHPUnit\Framework\TestCase;

final class FileRepositoryTest extends TestCase
{
    private FileRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new FileRepository($wpdb);
    }

    public function test_create_inserts_row_and_returns_id(): void
    {
        $id = $this->repo->create([
            'name'     => 'records.json',
            'filename' => 'records-abc123.json',
            'path'     => '/uploads/records-abc123.json',
            'type'     => 'application/json',
            'size'     => 1024,
        ]);
        self::assertIsInt($id);
        self::assertGreaterThan(0, $id);
    }

    public function test_find_returns_stored_row(): void
    {
        $id = $this->repo->create([
            'name' => 'a.json', 'filename' => 'a.json', 'path' => '/a', 'type' => 'application/json', 'size' => 1,
        ]);
        $row = $this->repo->find($id);
        self::assertIsArray($row);
        self::assertSame('a.json', $row['name']);
        self::assertSame('/a', $row['path']);
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find(9999));
    }

    public function test_all_returns_every_row(): void
    {
        $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/a', 'type' => 'application/json', 'size' => 1]);
        $this->repo->create(['name' => 'b', 'filename' => 'b', 'path' => '/b', 'type' => 'application/xml', 'size' => 2]);
        self::assertCount(2, $this->repo->all());
    }

    public function test_delete_removes_row(): void
    {
        $id = $this->repo->create(['name' => 'x', 'filename' => 'x', 'path' => '/x', 'type' => 'application/json', 'size' => 1]);
        self::assertTrue($this->repo->delete($id));
        self::assertNull($this->repo->find($id));
    }

    public function test_delete_returns_false_when_missing(): void
    {
        self::assertFalse($this->repo->delete(4242));
    }

    public function test_create_sets_uploaded_at_if_omitted(): void
    {
        $id = $this->repo->create(['name' => 'a', 'filename' => 'a', 'path' => '/a', 'type' => 'application/json', 'size' => 1]);
        $row = $this->repo->find($id);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) $row['uploaded_at']);
    }
}
