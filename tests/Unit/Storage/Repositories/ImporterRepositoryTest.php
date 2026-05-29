<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\ImporterRepository;
use PHPUnit\Framework\TestCase;

final class ImporterRepositoryTest extends TestCase
{
    private ImporterRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new \wpdb();
        $this->repo = new ImporterRepository($wpdb);
    }

    public function test_create_stores_minimal_row_with_draft_status(): void
    {
        $id = $this->repo->create(['id' => 'uuid-1', 'name' => 'Products']);
        self::assertSame('uuid-1', $id);
        $row = $this->repo->find('uuid-1');
        self::assertSame('Products', $row['name']);
        self::assertSame('draft', $row['status']);
    }

    public function test_create_encodes_json_columns(): void
    {
        $this->repo->create([
            'id'            => 'uuid-2',
            'name'          => 'X',
            'source_config' => ['url' => 'https://api.example/x'],
            'field_mapping' => ['title' => 'name'],
            'settings'      => ['note' => 'ok'],
        ]);
        $row = $this->repo->find('uuid-2');
        self::assertSame(['url' => 'https://api.example/x'], $row['source_config']);
        self::assertSame(['title' => 'name'], $row['field_mapping']);
        self::assertSame(['note' => 'ok'], $row['settings']);
    }

    public function test_update_merges_partial_fields(): void
    {
        $this->repo->create(['id' => 'uuid-3', 'name' => 'Orig']);
        $this->repo->update('uuid-3', ['name' => 'Patched', 'status' => 'published']);
        $row = $this->repo->find('uuid-3');
        self::assertSame('Patched', $row['name']);
        self::assertSame('published', $row['status']);
    }

    public function test_update_returns_false_when_id_missing(): void
    {
        self::assertFalse($this->repo->update('nope', ['name' => 'x']));
    }

    public function test_find_returns_null_when_missing(): void
    {
        self::assertNull($this->repo->find('nope'));
    }

    public function test_all_returns_rows_with_decoded_json(): void
    {
        $this->repo->create(['id' => 'u1', 'name' => 'A', 'field_mapping' => ['x' => 'y']]);
        $this->repo->create(['id' => 'u2', 'name' => 'B']);
        $rows = $this->repo->all();
        self::assertCount(2, $rows);
        $byId = [];
        foreach ($rows as $row) {
            $byId[$row['id']] = $row;
        }
        self::assertSame(['x' => 'y'], $byId['u1']['field_mapping']);
    }

    public function test_delete_removes_row(): void
    {
        $this->repo->create(['id' => 'u9', 'name' => 'X']);
        self::assertTrue($this->repo->delete('u9'));
        self::assertNull($this->repo->find('u9'));
    }

    public function test_create_defaults_entity_type_to_post(): void
    {
        $id = $this->repo->create(['id' => 'r-1', 'name' => 'Row 1']);
        $row = $this->repo->find($id);
        self::assertSame('post', $row['entity_type']);
    }

    public function test_create_preserves_explicit_entity_type(): void
    {
        $id = $this->repo->create(['id' => 'r-2', 'name' => 'Row 2', 'entity_type' => 'user']);
        $row = $this->repo->find($id);
        self::assertSame('user', $row['entity_type']);
    }
}
