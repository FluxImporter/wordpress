<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Storage\Repositories\SourceRepository;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Saved sources (spec U1, U3): rows, unique names, compare-and-set writes and the staged-file index.
 */
final class SourceRepositoryTest extends TestCase
{
    public function test_creates_reads_and_updates_by_revision(): void
    {
        $repo = new SourceRepository(new wpdb());

        $row = $repo->create(['name' => 'Feed', 'url' => 'https://example.com/a.csv', 'delimiter' => ';']);

        self::assertIsArray($row);
        self::assertSame('url', $row['kind']);
        self::assertSame(';', $row['delimiter']);
        self::assertNull($row['credential']);
        self::assertNull($row['lastFetch']);
        self::assertSame(1, $row['revision']);
        self::assertNull($repo->create(['name' => 'Feed', 'url' => 'https://example.com/b.csv']), 'names are unique');
        self::assertSame($row['id'], $repo->findByName('Feed')['id'] ?? null);

        $fetch = new LastFetch('2026-12-01T00:00:00.000Z', 200, '"e"', null, str_repeat('a', 64), 3, str_repeat('b', 32));
        $updated = $repo->update((string) $row['id'], 1, ['lastFetch' => $fetch, 'fetchState' => ['step' => 2]]);

        self::assertIsArray($updated);
        self::assertSame(2, $updated['revision']);
        self::assertEquals($fetch, $updated['lastFetch']);
        self::assertSame(['step' => 2], $updated['fetchState']);
        self::assertTrue($repo->usesStaged(str_repeat('b', 32)));
        self::assertFalse($repo->usesStaged(str_repeat('c', 32)));
        self::assertNull($repo->update((string) $row['id'], 1, ['name' => 'Stale']), 'a stale revision writes nothing');

        $cleared = $repo->update((string) $row['id'], 2, ['lastFetch' => null, 'fetchState' => null, 'delimiter' => null]);
        self::assertIsArray($cleared);
        self::assertNull($cleared['lastFetch']);
        self::assertNull($cleared['delimiter']);
        self::assertFalse($repo->usesStaged(str_repeat('b', 32)));

        self::assertFalse($repo->delete((string) $row['id'], 2));
        self::assertTrue($repo->delete((string) $row['id'], 3));
        self::assertNull($repo->find((string) $row['id']));
    }

    public function test_keeps_a_provider_source_s_kind_and_config(): void
    {
        $repo = new SourceRepository(new wpdb());

        $row = $repo->create([
            'name'   => 'Files',
            'kind'   => 'sftp',
            'config' => ['host' => 'sftp.example.com', 'credentials' => ['password' => 'sftp-pass']],
        ]);

        self::assertIsArray($row);
        self::assertSame('sftp', $row['kind']);
        self::assertNull($row['url']);
        self::assertSame(['host' => 'sftp.example.com', 'credentials' => ['password' => 'sftp-pass']], $row['config']);
        self::assertCount(1, $repo->all());
    }
}
