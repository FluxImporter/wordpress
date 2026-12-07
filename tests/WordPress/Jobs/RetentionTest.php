<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Retention;
use FluxImporter\Jobs\Rollback;
use FluxImporter\Notifications\NotificationRepository;
use FluxImporter\Plugin;
use FluxImporter\Schedules\RunnerJobs;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Retention's edges (spec R13): a purging import can't be rolled back and its unfinished rollback fails
 * `rollback_original_gone`; the tick prunes at most hourly.
 */
final class RetentionTest extends TestCase
{
    use JobFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        delete_transient(RunnerJobs::PRUNED_TRANSIENT);
    }

    protected function tearDown(): void
    {
        delete_transient(RunnerJobs::PRUNED_TRANSIENT);
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_a_purging_import_cannot_be_rolled_back(): void
    {
        $templateId = $this->saveTemplate('Purging');
        $import = (int) $this->import($templateId, $this->upload("sku,name,price\nP1,Lamp,1\n"))['id'];
        $rollback = Plugin::getInstance()->container()->get(Rollback::class);
        $started = $rollback->start($import);
        $row = (array) self::jobRows()->find($import);
        self::jobRows()->writeAt($import, (int) $row['version'], ['stats' => ['purging' => true] + $row['stats']]);

        $done = self::runner()->runToEnd($started);

        self::assertSame('failed', $done['status']);
        self::assertSame('rollback_original_gone', $done['error']['code']);
        self::assertNotNull(get_post(self::postFor('P1')->ID), 'nothing was deleted');

        $other = (int) $this->import($templateId, $this->upload("sku,name,price\nP1,Lamp,2\n"))['id'];
        $row = (array) self::jobRows()->find($other);
        self::jobRows()->writeAt($other, (int) $row['version'], ['stats' => ['purging' => true] + $row['stats']]);
        $refused = $this->call('POST', '/jobs/' . $other . '/rollback', ['dryRun' => true]);
        self::assertSame(409, $refused->get_status());
        self::assertSame(
            'The import is past the retention period and being deleted',
            $refused->get_data()['data']['reason'],
        );
    }

    public function test_the_tick_prunes_at_most_hourly(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Hourly');
        $first = (int) $this->import($templateId, $this->upload("sku,name,price\nH1,Lamp,1\n"))['id'];
        $second = (int) $this->import($templateId, $this->upload("sku,name,price\nH1,Lamp,2\n"))['id'];
        $longAgo = gmdate('Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS);
        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $first]);
        $c = Plugin::getInstance()->container();
        $jobs = new RunnerJobs($c->get(JobRunner::class), $c->get(JobRepository::class), $c->get(Retention::class));
        // WordPress Task 27: the emails sent about a job go with it.
        $notifications = $c->get(NotificationRepository::class);
        $told = [['kind' => 'summary', 'to' => 'a@example.com', 'at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'ok' => true]];
        $notifications->add('0b6e1f8e-9999-4c4e-9a52-6c1b2f0d9a99', $first, $told);

        $jobs->prune(60.0);
        self::assertNull(self::jobRows()->find($first));
        self::assertSame([], $notifications->forJob($first));

        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $second]);
        $jobs->prune(60.0);
        self::assertNotNull(self::jobRows()->find($second), 'within the hour the tick does not prune again');

        delete_transient(RunnerJobs::PRUNED_TRANSIENT);
        $jobs->prune(60.0);
        self::assertNull(self::jobRows()->find($second));
    }

    public function test_retention_keeps_to_its_time_and_carries_on_at_the_next_tick(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Budget');
        $old = [];
        foreach ([1, 2, 3] as $n) {
            $old[] = (int) $this->import($templateId, $this->upload("sku,name,price\nB1,Lamp,{$n}\n"))['id'];
        }
        $longAgo = gmdate('Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS);
        foreach ($old as $job) {
            $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $job]);
        }
        // Each look at the clock costs a second: a two-second run has time for a few deletes only.
        $now = (float) time();
        $clock = static function () use (&$now): float {
            $now += 1.0;
            return $now;
        };
        $c = Plugin::getInstance()->container();
        $retention = new Retention(
            $c->get(JobRepository::class),
            $c->get(\FluxImporter\Jobs\RecordRepository::class),
            $c->get(\FluxImporter\Jobs\Journal::class),
            $c->get(JobRunner::class),
            $clock,
        );
        $jobs = new RunnerJobs($c->get(JobRunner::class), $c->get(JobRepository::class), $retention);
        $left = static fn (): int => count(array_filter($old, static fn (int $id): bool => null !== self::jobRows()->find($id)));

        $jobs->prune(2.0);
        self::assertGreaterThan(0, $left(), 'the run stopped at its time');
        self::assertFalse(get_transient(RunnerJobs::PRUNED_TRANSIENT), 'so the next tick carries on');

        for ($tick = 0; $tick < 10 && $left() > 0; ++$tick) {
            $jobs->prune(2.0);
        }
        self::assertSame(0, $left(), 'later ticks finish it');
        $jobs->prune(2.0);
        self::assertNotFalse(get_transient(RunnerJobs::PRUNED_TRANSIENT), 'caught up, it waits an hour');
    }
}
