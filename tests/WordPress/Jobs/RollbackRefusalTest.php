<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Which imports can be rolled back and what a rollback does around it (spec R10, R14, R15): refusals, no cancel, the
 * schedule paused and its last import forgotten, and the routes' views and lists.
 */
final class RollbackRefusalTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_refuses_what_cannot_be_rolled_back(): void
    {
        $templateId = $this->saveTemplate('Refusals');
        $dry = $this->dryRun($templateId, $this->upload("sku,name,price\nF1,Lamp,1\n"));
        $import = $this->import($templateId, $this->upload("sku,name,price\nF1,Lamp,1\n"));
        $unfinished = self::runner()->create(
            $templateId,
            new JobSource(JobSource::FILE, $this->tempFile("sku,name,price\nF2,Clock,1\n")),
            ['origin' => 'cli'],
        );
        $old = $this->import($this->saveTemplate('Before the journal'), $this->upload("sku,name,price\nF3,Board,1\n"));
        $row = (array) self::jobRows()->find((int) $old['id']);
        $stats = $row['stats'];
        unset($stats['journal']);
        self::assertTrue(self::jobRows()->writeAt((int) $old['id'], (int) $row['version'], ['stats' => $stats]));
        $rollback = self::rollback()->start((int) $import['id']);

        foreach (
            [
            [(int) $dry['id'], 'A dry run wrote nothing to roll back'],
            [$unfinished, 'The import hasn\'t finished; cancel it first'],
            [(int) $old['id'], 'The import ran before Flux Importer kept a journal, so it can\'t be rolled back'],
            [(int) $import['id'], 'The import was already rolled back'],
            [$rollback, 'A rollback can\'t be rolled back'],
            ] as [$id, $reason]
        ) {
            $response = $this->call('POST', '/jobs/' . $id . '/rollback', ['dryRun' => true]);
            self::assertSame(409, $response->get_status(), $reason);
            self::assertSame($reason, $response->get_data()['data']['reason']);
        }
        self::assertSame(404, $this->call('POST', '/jobs/999999/rollback')->get_status());

        $cancel = $this->call('POST', '/jobs/' . $rollback . '/cancel');
        self::assertSame(409, $cancel->get_status(), 'a half-done rollback is continued, not cancelled');
        self::assertSame('created', self::runner()->get($rollback)['status']);
        self::assertSame($unfinished, self::runner()->active($templateId)['id'] ?? null, 'a rollback is never active');
    }

    public function test_a_rollback_of_a_scheduled_import_pauses_its_schedule(): void
    {
        $templateId = $this->saveTemplate('Scheduled');
        $import = $this->import($templateId, $this->upload("sku,name,price\nS1,Lamp,1\n"));
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $schedule = $schedules->create([
            'name' => 'Rolled back ' . wp_rand(),
            'templateId' => $templateId,
            'templateRevision' => 1,
            'sourceId' => 'none',
            'cron' => '0 6 * * *',
            'enabled' => true,
            'publish' => true,
            'createdBy' => 1,
            'lastImport' => ['sha256' => 'x', 'stagedId' => 'y', 'jobId' => (int) $import['id']],
        ]);
        self::assertIsArray($schedule);
        self::jobRows()->update((int) $import['id'], ['schedule_id' => $schedule['id']]);

        $dry = $this->call('POST', '/jobs/' . $import['id'] . '/rollback', ['dryRun' => true]);
        self::assertSame(201, $dry->get_status());
        self::assertTrue($schedules->find($schedule['id'])['enabled'], 'a dry rollback pauses nothing');

        self::rollback()->start((int) $import['id']);

        $after = (array) $schedules->find($schedule['id']);
        self::assertFalse($after['enabled']);
        self::assertSame('rolled_back', $after['pause']['reason']);
        self::assertNull($after['lastImport'], 'the feed is imported again on the next run');
    }

    public function test_the_views_and_lists_show_rollbacks(): void
    {
        $templateId = $this->saveTemplate('Lists');
        $import = $this->import($templateId, $this->upload("sku,name,price\nV1,Lamp,1\n"));
        $dry = $this->call('POST', '/jobs/' . $import['id'] . '/rollback', ['dryRun' => true])->get_data();
        $real = $this->call('POST', '/jobs/' . $import['id'] . '/rollback')->get_data();

        self::assertSame(['rollback', true, (int) $import['id']], [$dry['kind'], $dry['dryRun'], $dry['rollbackOf']]);
        self::assertSame(1, $real['recordTotal'], 'one journal row');
        self::assertSame($real['id'], self::runner()->get((int) $import['id'])['rolledBackBy']);
        $dryRuns = array_column($this->call('GET', '/jobs?dryRun=1&limit=100')->get_data()['items'], 'id');
        self::assertNotContains($dry['id'], $dryRuns, 'dry rollbacks are the dialog\'s own');
        $jobs = array_column($this->call('GET', '/jobs?limit=100')->get_data()['items'], 'id');
        self::assertContains($real['id'], $jobs);

        $this->drive((int) $real['id']);
        $changes = $this->call('GET', '/jobs/' . $real['id'] . '/records?filter=change')->get_data();
        self::assertSame(1, $changes['total'], 'the reverted row is a change');
        self::assertSame(['reverted', 'delete'], [$changes['items'][0]['status'], $changes['items'][0]['action']]);
    }

    public function test_plan_and_start_refuse_a_missing_job(): void
    {
        $this->expectException(JobException::class);
        $this->expectExceptionMessage('Job not found');
        self::rollback()->plan(999999);
    }

    private static function rollback(): Rollback
    {
        return Plugin::getInstance()->container()->get(Rollback::class);
    }
}
