<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;

/**
 * The hooks other plugins build on (spec J13, docs/hooks.md): `flux_importer/record_written` after each write with
 * its context, `flux_importer/job_finished` once per real job; nothing on a dry run; a throwing listener warns
 * `hook_failed` and the write stands; delivery is at least once across a killed step.
 */
final class HooksTest extends TestCase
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

    public function test_record_written_fires_after_create_and_update_with_context(): void
    {
        $templateId = $this->saveTemplate('Hooked');
        $this->import($templateId, $this->upload("sku,name,price\nH1,Lamp,12\n"));

        $calls = [];
        $listen = static function (int $id, array $context) use (&$calls): void {
            $calls[] = [$id, $context, get_post($id)->post_title, get_post_meta($id, 'price', true)];
        };
        add_action(Hooks::RECORD_WRITTEN, $listen, 10, 2);
        try {
            $job = $this->import($templateId, $this->upload("sku,name,price\nH1,Lamp,13\nH2,Clock,7\n"));
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $listen, 10);
        }

        self::assertCount(2, $calls);
        [$id, $context, $title, $price] = $calls[0];
        self::assertSame(self::postFor('H1')->ID, $id);
        self::assertSame(['Lamp', '13'], [$title, $price], 'the listener sees the written post');
        self::assertSame([
            'entity' => 'post',
            'action' => 'update',
            'job_id' => (int) $job['id'],
            'template_id' => $templateId,
            'schedule_id' => null,
            'owner' => '',
            'key' => 'H1',
            'changes' => [['field' => 'meta:price', 'before' => '12', 'after' => 13]],
        ], $context);
        self::assertSame('create', $calls[1][1]['action']);
        self::assertSame(self::postFor('H2')->ID, $calls[1][0]);
    }

    public function test_not_fired_on_dry_run(): void
    {
        $fired = [];
        $listen = static function (int $id) use (&$fired): void {
            $fired[] = $id;
        };
        add_action(Hooks::RECORD_WRITTEN, $listen);
        add_action(Hooks::JOB_FINISHED, $listen);
        try {
            $dry = $this->dryRun($this->saveTemplate('Quiet'), $this->upload("sku,name,price\nQ1,Lamp,12\n"));
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $listen);
            remove_action(Hooks::JOB_FINISHED, $listen);
        }
        self::assertSame('completed', $dry['status']);
        self::assertSame([], $fired);
    }

    public function test_job_finished_fires_once_with_counters(): void
    {
        $calls = [];
        $listen = static function (int $id, array $summary) use (&$calls): void {
            $calls[] = [$id, $summary];
        };
        add_action(Hooks::JOB_FINISHED, $listen, 10, 2);
        try {
            $templateId = $this->saveTemplate('Finished');
            $job = $this->import($templateId, $this->upload("sku,name,price\nF1,Lamp,12\nF2,Clock,abc\n"));
            // A step of a finished job ends nothing again.
            self::runner()->step((int) $job['id']);
        } finally {
            remove_action(Hooks::JOB_FINISHED, $listen, 10);
        }

        self::assertCount(1, $calls);
        self::assertSame((int) $job['id'], $calls[0][0]);
        self::assertSame('completed', $calls[0][1]['status']);
        self::assertSame([1, 1], [$calls[0][1]['counters']['created'], $calls[0][1]['counters']['failed']]);
        self::assertSame(
            ['template_id' => $templateId, 'schedule_id' => null, 'origin' => 'api', 'kind' => 'import'],
            array_intersect_key($calls[0][1], ['template_id' => 0, 'schedule_id' => 0, 'origin' => 0, 'kind' => 0]),
        );
    }

    public function test_throwing_listener_warns_hook_failed_and_write_stands(): void
    {
        $throw = static function (): void {
            throw new RuntimeException('listener broke');
        };
        add_action(Hooks::RECORD_WRITTEN, $throw);
        try {
            $job = $this->import($this->saveTemplate('Throwing'), $this->upload("sku,name,price\nX1,Lamp,12\n"));
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $throw);
        }

        self::assertSame(['completed', 1, 0], [$job['status'], $job['counters']['created'], $job['counters']['failed']]);
        self::assertSame('Lamp', self::postFor('X1')->post_title);
        $row = self::rows((int) $job['id'])[0];
        self::assertSame(RecordRow::CREATED, $row->status);
        self::assertSame([[
            'code' => 'hook_failed',
            'message' => 'A listener of flux_importer/record_written failed: listener broke',
        ]], $row->warnings);
    }

    public function test_killed_step_fires_again_only_for_the_unfinished_record(): void
    {
        $prefix = 'hook-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $id = $this->committedJob($prefix, 5);

        // The process dies inside the third record's listener: after the write, before its row turned final.
        $out = self::child(sprintf(
            'add_action(%s, function ($id, $c) { echo $c["key"], " "; if (str_ends_with($c["key"], "-3")) { exit(1); } }, 10, 2);'
            . ' \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class)->step(%d);',
            var_export(Hooks::RECORD_WRITTEN, true),
            $id,
        ));
        self::assertSame(sprintf('%1$s-1 %1$s-2 %1$s-3 ', $prefix), $out);

        $keys = [];
        $listen = static function (int $post, array $context) use (&$keys): void {
            $keys[] = $context['key'];
        };
        add_action(Hooks::RECORD_WRITTEN, $listen, 10, 2);
        try {
            $job = self::runner()->runToEnd($id);
        } finally {
            remove_action(Hooks::RECORD_WRITTEN, $listen, 10);
        }

        self::assertSame('completed', $job['status']);
        self::assertSame([$prefix . '-3', $prefix . '-4', $prefix . '-5'], $keys, 'record 3 fires again; 1 and 2 do not');
        self::assertSame(5, $job['counters']['created']);
        self::assertCount(1, self::postsFor($prefix . '-3'));
    }

    public function test_job_finished_fires_once_each_time_a_run_ends(): void
    {
        $calls = [];
        $listen = static function (int $id, array $summary) use (&$calls): void {
            $calls[] = [$id, $summary['status']];
        };
        add_action(Hooks::JOB_FINISHED, $listen, 10, 2);
        try {
            $templateId = $this->saveTemplate('Runs end');
            $csv = "sku,name,price\nD1,Lamp,12\n";
            $path = $this->tempFile($csv);

            // Fail, then cancel: one run ended.
            $cancelled = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
            unlink($path);
            self::assertSame('failed', self::runner()->step($cancelled)->status);
            self::runner()->transition($cancelled, 'cancel');

            // Fail, resume, complete: two runs ended.
            file_put_contents($path, $csv);
            $resumed = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
            unlink($path);
            self::assertSame('failed', self::runner()->step($resumed)->status);
            file_put_contents($path, $csv);
            self::runner()->transition($resumed, 'resume');
            self::assertSame('completed', self::runner()->runToEnd($resumed)['status']);

            // Complete, then the same run finalised again: one.
            $completed = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
            self::assertSame('completed', self::runner()->runToEnd($completed)['status']);
            $finished = new \ReflectionMethod(JobRunner::class, 'finished');
            $finished->invoke(self::runner(), self::jobRows()->find($completed));
            self::runner()->step($completed);
        } finally {
            remove_action(Hooks::JOB_FINISHED, $listen, 10);
        }

        self::assertSame([
            [$cancelled, 'failed'],
            [$resumed, 'failed'],
            [$resumed, 'completed'],
            [$completed, 'completed'],
        ], $calls);
    }

    public function test_a_resume_racing_a_failure_still_announces_the_failure_then_the_next_run(): void
    {
        global $wpdb;
        $calls = [];
        $listen = static function (int $id, array $summary) use (&$calls): void {
            $calls[] = $summary['status'];
        };
        $templateId = $this->saveTemplate('Racing resume');
        $csv = "sku,name,price\nRR1,Lamp,12\n";
        $path = $this->tempFile($csv);
        $id = self::runner()->create($templateId, new JobSource(JobSource::FILE, $path), ['origin' => 'cli']);
        unlink($path);
        // The resume commits right after the step saves the failure, before anything else runs.
        $failed = false;
        $race = static function (string $query) use (&$race, &$failed, $wpdb, $id, $path, $csv): string {
            $jobs = 'UPDATE ' . $wpdb->prefix . 'fluximporter_jobs';
            if (! $failed && str_starts_with($query, $jobs) && str_contains($query, "'failed'")) {
                $failed = true;
                return $query;
            }
            if ($failed) {
                remove_filter('query', $race);
                file_put_contents($path, $csv);
                self::runner()->transition($id, 'resume');
            }
            return $query;
        };
        add_action(Hooks::JOB_FINISHED, $listen, 10, 2);
        add_filter('query', $race);
        try {
            // The step returns the job as it is after it: already resumed.
            self::runner()->step($id);
            remove_filter('query', $race);
            self::assertSame('completed', self::runner()->runToEnd($id)['status']);
        } finally {
            remove_filter('query', $race);
            remove_action(Hooks::JOB_FINISHED, $listen, 10);
        }

        self::assertSame(['failed', 'completed'], $calls);
    }
}
