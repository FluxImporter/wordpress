<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Retention;
use FluxImporter\Jobs\Rollback;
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

        $jobs->prune();
        self::assertNull(self::jobRows()->find($first));

        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['created_at' => $longAgo], ['id' => $second]);
        $jobs->prune();
        self::assertNotNull(self::jobRows()->find($second), 'within the hour the tick does not prune again');

        delete_transient(RunnerJobs::PRUNED_TRANSIENT);
        $jobs->prune();
        self::assertNull(self::jobRows()->find($second));
    }
}
