<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Steps, leases and resuming (parity slice 6, spec J7, J10): a step killed mid-record resumes from the saved cursor,
 * repairs the record it was writing, and rewrites none it finished.
 */
final class JobRunnerTest extends TestCase
{
    use JobFixtures;

    /** @var list<callable(): void> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $undo) {
            $undo();
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_killed_chunk_resumes_without_rewriting_records(): void
    {
        $prefix = 'kill-' . bin2hex(random_bytes(4));
        // The step runs in another process, which sees only what is committed.
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 10);

        // The process dies inside the third record's write, after WordPress saved the post.
        $out = self::child(sprintf(
            '$n = 0; add_action("save_post", function () use (&$n) { if (3 === ++$n) { echo "killed"; exit(1); } });'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            $id,
        ));
        self::assertStringEndsWith('killed', $out);
        $job = self::jobRows()->find($id);
        self::assertSame(['running', 2, null], [$job['status'], $job['cursor']['seq'], $job['leaseHolder']], 'the cursor stands after record 2; the shutdown let go of the lease');
        $rows = self::rows($id);
        self::assertSame([RecordRow::CREATED, RecordRow::CREATED, RecordRow::WRITING], array_map(static fn (RecordRow $r): string => $r->status, $rows));

        $saved = [];
        $track = static function (int $post) use (&$saved): void {
            $saved[] = (string) get_post_meta($post, '_flux_importer_key', true);
        };
        add_action('save_post', $track);
        try {
            $job = self::runner()->runToEnd($id);
        } finally {
            remove_action('save_post', $track);
        }

        self::assertSame('completed', $job['status']);
        self::assertSame(10, $job['counters']['created'], (string) wp_json_encode($job['counters']));
        self::assertSame(0, $job['counters']['failed']);
        self::assertNotContains($prefix . '-1', $saved, 'record 1 was not written again');
        self::assertNotContains($prefix . '-2', $saved, 'record 2 was not written again');
        self::assertContains($prefix . '-3', $saved, 'record 3 was repaired');
        for ($i = 1; $i <= 10; ++$i) {
            self::assertCount(1, self::postsFor($prefix . '-' . $i), 'one post for record ' . $i);
        }
        self::assertSame('3', get_post_meta(self::postFor($prefix . '-3')->ID, 'price', true));
        self::assertSame(
            array_fill(0, 10, RecordRow::CREATED),
            array_map(static fn (RecordRow $r): string => $r->status, self::rows($id)),
        );
    }

    public function test_a_spent_budget_ends_the_step_after_each_record_and_resumes_where_it_stopped(): void
    {
        $templateId = $this->saveTemplate('Budget');
        $dry = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nB1,Lamp,12\nB2,Clock,7\nB3,Board,3\n"),
            'dryRun' => true,
        ])->get_data();
        $statuses = [];
        do {
            $step = self::runner()->step((int) $dry['id'], 0.0);
            $statuses[] = $step->status . ($step->more ? '+' : '');
        } while ($step->more && count($statuses) < 10);

        self::assertSame(['running+', 'running+', 'running+', 'completed'], $statuses);
        self::assertSame(3, $step->counters['created']);
    }

    public function test_pause_resume_cancel_follow_the_transitions(): void
    {
        $templateId = $this->saveTemplate('Transitions');
        $id = (int) $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId' => $this->upload("sku,name,price\nT1,Lamp,12\n"),
            'dryRun' => true,
        ])->get_data()['id'];

        self::assertSame('paused', $this->call('POST', '/jobs/' . $id . '/pause')->get_data()['status']);
        self::assertFalse(self::runner()->step($id)->more, 'a paused job does not step');
        $again = $this->call('POST', '/jobs/' . $id . '/pause');
        self::assertSame([409, 'invalid_transition', 'paused'], [$again->get_status(), $again->get_data()['code'], $again->get_data()['data']['jobStatus']]);
        self::assertSame('running', $this->call('POST', '/jobs/' . $id . '/resume')->get_data()['status']);
        self::assertSame('cancelled', $this->call('POST', '/jobs/' . $id . '/cancel')->get_data()['status']);
        $resume = $this->call('POST', '/jobs/' . $id . '/resume');
        self::assertSame([409, 'invalid_transition'], [$resume->get_status(), $resume->get_data()['code']]);
        self::assertSame(404, $this->call('POST', '/jobs/999999/cancel')->get_status());
    }

    public function test_the_lists_page_and_count_real_jobs_and_dry_runs_apart(): void
    {
        $templateId = $this->saveTemplate('Lists');
        $fileId = $this->upload("sku,name,price\nL1,Lamp,12\n");
        $this->import($templateId, $fileId);
        $this->dryRun($templateId, $fileId);
        $this->dryRun($templateId, $fileId);

        $dry = $this->call('GET', '/jobs?dryRun=1&limit=1')->get_data();
        self::assertCount(1, $dry['items']);
        self::assertTrue($dry['hasMore']);
        self::assertGreaterThanOrEqual(3, $dry['total']);
        $next = $this->call('GET', '/jobs?dryRun=1&limit=1&cursor=' . $dry['cursor'])->get_data();
        self::assertLessThan($dry['items'][0]['id'], $next['items'][0]['id']);
        $real = $this->call('GET', '/jobs')->get_data();
        self::assertSame([false], array_values(array_unique(array_column($real['items'], 'dryRun'))));
        self::assertSame('Lists', $real['items'][0]['templateName']);
    }

    public function test_idle_dry_runs_are_cleared_with_their_rows(): void
    {
        global $wpdb;
        $templateId = $this->saveTemplate('Idle');
        $dry = $this->dryRun($templateId, $this->upload("sku,name,price\nI1,Lamp,12\n"));
        $fresh = $this->dryRun($templateId, $this->upload("sku,name,price\nI2,Lamp,12\n"));
        $wpdb->update($wpdb->prefix . 'fluximporter_jobs', ['updated_at' => gmdate('Y-m-d H:i:s', time() - 3601)], ['id' => $dry['id']]);

        self::assertGreaterThanOrEqual(1, self::runner()->clearDryRuns());
        self::assertNull(self::jobRows()->find((int) $dry['id']));
        self::assertSame([], self::rows((int) $dry['id']));
        self::assertNotNull(self::jobRows()->find((int) $fresh['id']), 'a dry run used within the hour stays');
        self::assertSame(3600000, JobRunner::DRY_RUN_IDLE_MS);
    }
}
