<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Schedules\ScheduleRepository;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Schedule rows (spec C1, C2): unique names, the route revision apart from the storage version, JSON fields.
 */
final class ScheduleRepositoryTest extends TestCase
{
    public function test_creates_reads_and_writes_by_version(): void
    {
        $repo = new ScheduleRepository(new wpdb());
        $row = $repo->create(self::fields('Nightly'));

        self::assertIsArray($row);
        self::assertSame('Nightly', $row['name']);
        self::assertSame('t-1', $row['templateId']);
        self::assertSame(3, $row['templateRevision']);
        self::assertTrue($row['publish']);
        self::assertTrue($row['enabled']);
        self::assertSame(7, $row['armedBy']);
        self::assertSame(1, $row['revision']);
        self::assertSame(1, $row['version']);
        self::assertSame(0, $row['launchFailures']);
        self::assertNull($row['pause']);
        self::assertNull($row['due']);
        self::assertNull($row['current']);
        self::assertSame('2026-12-02T06:00:00.000Z', $row['nextRunAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z$/', $row['createdAt']);
        self::assertNull($repo->create(self::fields('Nightly')), 'names are unique');
        self::assertSame($row['id'], $repo->findByName('Nightly')['id'] ?? null);

        // A scheduler write moves the version only; the route revision stays.
        $due = $repo->write((string) $row['id'], 1, ['due' => ['at' => '2026-12-02T06:00:00.000Z'], 'nextRunAt' => null]);
        self::assertIsArray($due);
        self::assertSame(2, $due['version']);
        self::assertSame(1, $due['revision']);
        self::assertSame(['at' => '2026-12-02T06:00:00.000Z'], $due['due']);
        self::assertNull($due['nextRunAt']);
        self::assertNull($repo->write((string) $row['id'], 1, ['enabled' => false]), 'a stale version loses');

        $paused = $repo->write((string) $row['id'], 2, [
            'enabled'   => false,
            'pause'     => ['reason' => 'fetch_failed', 'at' => '2026-12-02T06:05:00.000Z'],
            'revision'  => 2,
            'updatedBy' => 9,
        ]);
        self::assertIsArray($paused);
        self::assertFalse($paused['enabled']);
        self::assertSame('fetch_failed', $paused['pause']['reason'] ?? null);
        self::assertSame(2, $paused['revision']);
        self::assertSame(9, $paused['updatedBy']);

        self::assertCount(1, $repo->all());
        self::assertSame(1, $repo->count());
        self::assertCount(1, $repo->usingSource('s-1'));
        self::assertSame([], $repo->usingSource('s-2'));
        self::assertFalse($repo->delete((string) $row['id'], 2));
        self::assertTrue($repo->delete((string) $row['id'], 3));
        self::assertNull($repo->find((string) $row['id']));
    }

    public function test_keeps_the_missing_setting(): void
    {
        $repo = new ScheduleRepository(new wpdb());
        $none = $repo->create(self::fields('None'));
        self::assertIsArray($none);
        self::assertNull($none['missing'], 'none set: the template\'s own, as for a template without rules.missing');

        foreach (['Off' => false, 'Template' => 'template', 'Lower' => ['maxPercent' => 10]] as $name => $missing) {
            $row = $repo->create(['missing' => $missing] + self::fields($name));
            self::assertIsArray($row);
            self::assertSame($missing, $row['missing'], $name);
            self::assertSame($missing, $repo->find((string) $row['id'])['missing'] ?? null, $name);
        }

        $written = $repo->write((string) $none['id'], 1, ['missing' => ['maxPercent' => 0]]);
        self::assertSame(['maxPercent' => 0], $written['missing'] ?? null);
        $cleared = $repo->write((string) $none['id'], 2, ['missing' => null]);
        self::assertIsArray($cleared);
        self::assertNull($cleared['missing']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(string $name): array
    {
        return [
            'name'             => $name,
            'templateId'       => 't-1',
            'templateRevision' => 3,
            'sourceId'         => 's-1',
            'sourcePin'        => str_repeat('a', 64),
            'cron'             => '0 6 * * *',
            'publish'          => true,
            'enabled'          => true,
            'nextRunAt'        => '2026-12-02T06:00:00.000Z',
            'armedBy'          => 7,
            'createdBy'        => 7,
        ];
    }
}
