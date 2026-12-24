<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Importer\JobException;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\TriggerEndpoint;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\ScheduleHarness;
use PHPUnit\Framework\TestCase;

/**
 * The tick (spec C5-C12, C16): due marks, launches, pins, failures, jobs, the budget, the lock and the sweep.
 */
final class SchedulerTest extends TestCase
{
    private const URL = 'https://feeds.example.com/products.csv';

    private ScheduleHarness $h;

    protected function setUp(): void
    {
        $this->h = new ScheduleHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_launches_fetches_and_runs_the_job_as_its_owner(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        $template = $this->h->template();
        $id = $this->h->schedule($template, $source, ['publish' => false]);
        $this->h->jobs->chunks = 2;

        $this->h->scheduler->tick();

        $job = $this->h->jobs->created[1] ?? null;
        self::assertNotNull($job);
        self::assertSame($template, $job['templateId']);
        self::assertSame("sku,name\nA-1,Lamp\n", $job['body']);
        self::assertSame(['publish' => false, 'force' => false, 'scheduleId' => $id, 'missingUnset' => true], $job['options']);
        self::assertSame(ScheduleHarness::OWNER, $job['user'], 'the job is created as the owner');
        self::assertSame([ScheduleHarness::OWNER, ScheduleHarness::OWNER], $this->h->jobs->stepUsers);
        self::assertSame(0, get_current_user_id(), 'the user before is restored');
        $row = $this->h->row($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame(1, $row['lastLaunch']['jobId'] ?? null);
        self::assertNull($row['current'], 'the job ended within the tick');
        self::assertNull($row['due']);
        self::assertSame(hash('sha256', "sku,name\nA-1,Lamp\n"), $row['lastImport']['sha256'] ?? null);
        self::assertSame('2023-11-15T06:00:00.000Z', $row['nextRunAt'], 'the next run after now');
        self::assertFalse($this->h->scheduler->workLeft());
        self::assertSame([], $GLOBALS['wp_test_cron'], 'no work left, no continuation');
        self::assertSame(1, $row['revision'], 'a tick never moves the route revision');
    }

    public function test_unchanged_content_is_skipped_and_force_runs_it(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->scheduler->tick();
        self::assertCount(1, $this->h->jobs->created);

        $this->h->dueAgain($id);
        $this->h->scheduler->tick();
        self::assertCount(1, $this->h->jobs->created, 'the same content and template make no job');
        $row = $this->h->row($id);
        self::assertSame('unchanged', $row['lastLaunch']['outcome'] ?? null);
        self::assertArrayNotHasKey('jobId', $row['lastLaunch']);

        $this->h->schedules->write($id, (int) $row['version'], ['due' => ['at' => '2023-11-14T22:13:20.000Z', 'force' => true]]);
        $this->h->scheduler->tick();
        self::assertCount(2, $this->h->jobs->created, 'force runs it anyway');
        $forced = end($this->h->s->server->requests);
        self::assertIsArray($forced);
        self::assertArrayNotHasKey('if-none-match', $forced['headers'], 'a forced fetch is not conditional');
    }

    public function test_pins_and_the_owner_pause_before_any_fetch(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $template = $this->h->template();
        $source = $this->h->s->source(self::URL);
        $cases = [
            'template_changed' => function () use ($template): void {
                $row = $this->h->templates->find($template);
                $this->h->templates->update($template, (int) $row['revision'], ['description' => 'changed']);
            },
            'source_changed'   => function () use ($source): void {
                $row = $this->h->s->row($source);
                $this->h->s->sources->update($source, (int) $row['revision'], ['url' => self::URL . '?v=2']);
            },
            'creator_gone'     => static function (): void {
                $GLOBALS['wp_test_user_caps'][ScheduleHarness::OWNER] = ['manage_options' => false];
            },
        ];
        $codes = ['template_changed' => 'TEMPLATE_CHANGED', 'source_changed' => 'SOURCE_CHANGED', 'creator_gone' => 'CREATOR_GONE'];
        foreach ($cases as $reason => $change) {
            $id = $this->h->schedule($template, $source, ['name' => $reason]);
            $change();
            $requests = count($this->h->s->server->requests);
            $this->h->scheduler->tick();
            $row = $this->h->row($id);
            self::assertFalse($row['enabled'], $reason);
            self::assertSame($reason, $row['pause']['reason'] ?? null);
            self::assertSame('failed', $row['lastLaunch']['outcome'] ?? null);
            self::assertSame($codes[$reason], $row['lastLaunch']['errorCode'] ?? null);
            self::assertNull($row['nextRunAt'], 'a paused schedule has no next run');
            self::assertSame($requests, count($this->h->s->server->requests), $reason . ': no fetch');
            self::assertSame([], $this->h->jobs->created);
            $this->h->schedules->delete($id, (int) $row['version']);
        }

        $id = $this->h->schedule($template, $source, ['name' => 'gone', 'templateId' => 'no-such-template']);
        $this->h->scheduler->tick();
        self::assertSame('template_gone', $this->h->row($id)['pause']['reason'] ?? null);
    }

    public function test_transient_failures_pause_at_the_third_and_others_at_once(): void
    {
        $this->h->s->server->on(self::URL, new FakeResponse(500, ['Content-Type' => 'text/plain'], 'down'));
        $template = $this->h->template();
        $id = $this->h->schedule($template, $this->h->s->source(self::URL));
        foreach ([1, 2] as $n) {
            $this->h->scheduler->tick();
            $row = $this->h->row($id);
            self::assertTrue($row['enabled']);
            self::assertSame($n, $row['launchFailures']);
            self::assertSame('HTTP_ERROR', $row['lastLaunch']['errorCode'] ?? null);
            $this->h->dueAgain($id);
        }
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame(Scheduler::LAUNCH_FAILURES_TO_PAUSE, $row['launchFailures']);
        self::assertFalse($row['enabled']);
        self::assertSame('fetch_failed', $row['pause']['reason'] ?? null);
        self::assertStringContainsString('launch failed (HTTP_ERROR)', implode("\n", $this->h->logged));

        $other = $this->h->schedule($template, $this->h->s->source(self::URL . '?k', 'missing', 'Keyed'), ['name' => 'Keyed']);
        $this->h->scheduler->tick();
        $row = $this->h->row($other);
        self::assertSame('credential_missing', $row['pause']['reason'] ?? null);
        self::assertSame(0, $row['launchFailures'], 'a pause at once does not count');
    }

    public function test_job_errors_and_endings(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $template = $this->h->template();
        $source = $this->h->s->source(self::URL);

        $id = $this->h->schedule($template, $source, ['name' => 'Busy']);
        $this->h->jobs->refuse = new JobException('job_in_progress', 'A job of this template is running', 409);
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame('busy', $row['lastLaunch']['outcome'] ?? null);
        self::assertTrue($row['enabled']);
        self::assertSame(0, $row['launchFailures']);

        $this->h->dueAgain($id);
        $this->h->jobs->refuse = new JobException('template_not_runnable', 'The template can\'t run here', 422);
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame('invalid_template', $row['pause']['reason'] ?? null);
        self::assertSame('TEMPLATE_NOT_RUNNABLE', $row['lastLaunch']['errorCode'] ?? null);
        $this->h->schedules->delete($id, (int) $row['version']);
        $this->h->jobs->refuse = null;

        foreach (['failed' => 'job_failed', 'cancelled' => 'cancelled'] as $status => $reason) {
            $id = $this->h->schedule($template, $source, ['name' => $status]);
            $this->h->jobs->endWith[count($this->h->jobs->created) + 1] = $status;
            $this->h->scheduler->tick();
            $row = $this->h->row($id);
            self::assertSame($reason, $row['pause']['reason'] ?? null, $status);
            self::assertSame(count($this->h->jobs->created), $row['pause']['jobId'] ?? null);
            self::assertNull($row['current']);
            if ('failed' === $status) {
                self::assertNull($row['lastImport'], 'a failed job\'s content runs again');
            }
        }
    }

    public function test_the_launch_passes_the_schedule_missing_setting(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        $settings = ['None' => null, 'Template' => 'template', 'Off' => false, 'Lower' => ['maxPercent' => 5]];
        foreach ($settings as $name => $missing) {
            $this->h->schedule($this->h->template($name), $source, ['name' => $name, 'missing' => $missing]);
        }

        $this->h->scheduler->tick();

        $options = array_column($this->h->jobs->created, 'options');
        self::assertCount(4, $options);
        self::assertArrayNotHasKey('missing', $options[0]);
        self::assertTrue($options[0]['missingUnset'] ?? null, 'none set: saved before it could choose (Ruling 38)');
        self::assertArrayNotHasKey('missingUnset', $options[1]);
        self::assertArrayNotHasKey('missing', $options[1], '"template": the template\'s own');
        self::assertFalse($options[2]['missing'] ?? null);
        self::assertSame(['maxPercent' => 5], $options[3]['missing'] ?? null);
    }

    public function test_an_empty_feed_or_a_refused_missing_phase_pauses_it(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        foreach (['empty_feed', 'missing_refused'] as $verdict) {
            $id = $this->h->schedule($this->h->template($verdict), $source, ['name' => $verdict]);
            $jobId = count($this->h->jobs->created) + 1;
            $this->h->jobs->verdicts[$jobId] = $verdict;

            $this->h->scheduler->tick();

            $row = $this->h->row($id);
            self::assertFalse($row['enabled'], $verdict);
            self::assertSame($verdict, $row['pause']['reason'] ?? null);
            self::assertSame($jobId, $row['pause']['jobId'] ?? null);
            self::assertNull($row['nextRunAt']);
            self::assertNull($row['current']);
            self::assertSame($jobId, $row['lastImport']['jobId'] ?? null, 'what it imported stays imported');
        }

        // A completed job with no verdict leaves the schedule on.
        $id = $this->h->schedule($this->h->template('Fine'), $source, ['name' => 'Fine']);
        $this->h->scheduler->tick();
        self::assertTrue($this->h->row($id)['enabled']);
        self::assertNull($this->h->row($id)['pause']);
    }

    public function test_too_few_records_pauses_as_its_own_reason(): void
    {
        // WordPress Task 27 (carried from Task 26; EmDash `runVerdict`): a failed job's verdict names the pause, and a
        // failure with none is `job_failed`.
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        foreach (['too_few_records', 'empty_feed', 'job_failed'] as $reason) {
            $id = $this->h->schedule($this->h->template($reason), $source, ['name' => $reason]);
            $jobId = count($this->h->jobs->created) + 1;
            $this->h->jobs->endWith[$jobId] = 'failed';
            if ('job_failed' !== $reason) {
                $this->h->jobs->verdicts[$jobId] = $reason;
            }

            $this->h->scheduler->tick();

            $row = $this->h->row($id);
            self::assertSame($reason, $row['pause']['reason'] ?? null);
            self::assertSame($jobId, $row['pause']['jobId'] ?? null);
            self::assertNull($row['lastImport'], 'a failed job\'s content runs again');
        }
    }

    public function test_a_due_schedule_with_its_launch_in_flight_is_busy(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->chunks = 100;
        $this->h->jobs->secondsPerStep = 30.0;
        $this->h->scheduler->tick();
        self::assertSame('job', $this->h->row($id)['current']['phase'] ?? null);

        $this->h->dueAgain($id);
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame('busy', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame(1, $row['lastLaunch']['jobId'] ?? null);
        self::assertNull($row['due']);
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_a_tick_keeps_to_its_budget_and_schedules_the_rest(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->chunks = 5;
        $this->h->jobs->secondsPerStep = 8.0;
        $start = $this->h->s->clock->now;

        $this->h->scheduler->tick();
        self::assertSame([20.0, 12.0], $this->h->jobs->budgets, 'each chunk gets what is left of the tick; 4 s is too little');
        self::assertSame(2, $this->h->jobs->steps[1]);
        self::assertLessThanOrEqual($start + 20.0, $this->h->s->clock->now, 'one StepBudget, never more');
        self::assertTrue($this->h->scheduler->workLeft());
        self::assertSame(
            [['timestamp' => (int) $this->h->s->clock->now + 10, 'hook' => Scheduler::HOOK, 'args' => ['continue']]],
            $GLOBALS['wp_test_cron'],
        );

        $this->h->scheduler->tick();
        $this->h->scheduler->tick();
        self::assertSame(5, $this->h->jobs->steps[1]);
        self::assertNull($this->h->row($id)['current']);
        self::assertFalse($this->h->scheduler->workLeft());
    }

    public function test_rollbacks_and_retention_take_what_the_due_schedules_leave(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->secondsPerStep = 4.0;

        $this->h->scheduler->tick();

        self::assertSame(['step', 'rollbacks 16.0', 'prune 5.0'], $this->h->jobs->calls, 'after the schedule\'s unit');
        self::assertSame([], $GLOBALS['wp_test_cron'] ?? [], 'nothing is left');

        $this->h->jobs->calls = [];
        $this->h->jobs->rollbacksLeft = true;
        $this->h->scheduler->tick();
        self::assertSame(['rollbacks 20.0', 'prune 5.0'], $this->h->jobs->calls);
        self::assertSame(
            [['timestamp' => (int) $this->h->s->clock->now + 10, 'hook' => Scheduler::HOOK, 'args' => ['continue']]],
            $GLOBALS['wp_test_cron'],
            'a rollback left unfinished is continued soon',
        );
    }

    public function test_a_waiting_rollback_and_retention_keep_a_share_of_a_busy_tick(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        // A long import in flight would take the whole budget, chunk after chunk.
        $this->h->jobs->chunks = 100;
        $this->h->jobs->secondsPerStep = 4.0;
        $this->h->jobs->rollbacksWaiting = true;
        $this->h->jobs->retentionDue = true;

        $this->h->scheduler->tick();

        // 5 s are kept for the rollback and 5 s for retention: the import's chunks share the other 10 s, and the
        // rollback leaves retention its share of the 12 s left.
        self::assertSame([10.0, 6.0], $this->h->jobs->budgets);
        self::assertSame(['step', 'step', 'rollbacks 7.0', 'prune 5.0'], $this->h->jobs->calls);
    }

    public function test_a_tick_too_short_to_share_steps_the_rollback_first(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->budget = 5.0;
        $this->h->jobs->chunks = 100;
        $this->h->jobs->secondsPerStep = 4.0;
        $this->h->jobs->rollbacksWaiting = true;

        $this->h->scheduler->tick();

        // A 5 s host can't fit both: the rollback goes first, and the import's first unit still runs.
        self::assertSame(['rollbacks 5.0', 'prune 5.0', 'step'], $this->h->jobs->calls);
    }

    public function test_a_chunk_that_would_cross_the_budget_gets_only_what_is_left(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->chunks = 3;
        $this->h->jobs->secondsPerStep = 12.0;
        $start = $this->h->s->clock->now;

        $this->h->scheduler->tick();

        // The first chunk ends at 12 s; the second would run to 24 s, so it is given the 8 s left and pauses there.
        self::assertSame([20.0, 8.0], $this->h->jobs->budgets);
        self::assertSame($start + 20.0, $this->h->s->clock->now);
    }

    public function test_a_route_write_during_the_fetch_keeps_the_job(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->chunks = 2;
        // An administrator renames the schedule while its feed downloads: the row's version moves.
        $this->h->jobs->onCreate = function () use ($id): void {
            $row = $this->h->row($id);
            $this->h->schedules->write($id, (int) $row['version'], ['name' => 'Renamed', 'revision' => 2]);
        };

        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertSame('Renamed', $row['name']);
        self::assertSame(2, $this->h->jobs->steps[1] ?? null, 'the job created is the one the tick runs');
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame(1, $row['lastLaunch']['jobId'] ?? null);
        self::assertSame(1, $row['lastImport']['jobId'] ?? null);
        self::assertNull($row['current']);
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_adopts_only_the_job_its_own_launch_created(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $template = $this->h->template();
        $id = $this->h->schedule($template, $this->h->s->source(self::URL));
        $row = $this->h->row($id);
        // A request died after creating the launch's job and before recording it.
        $this->h->schedules->write($id, (int) $row['version'], [
            'due'     => null,
            'current' => ['phase' => 'fetch', 'claimedAt' => Scheduler::iso($this->h->s->clock->now - 30), 'launch' => 'c1'],
        ]);
        $orphan = $this->h->jobs->seed($template, Scheduler::iso($this->h->s->clock->now - 10), $id . ':c1');

        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame($orphan, $row['lastLaunch']['jobId'] ?? null);
        self::assertSame(1, $this->h->jobs->steps[$orphan] ?? null, 'the orphan job is run to its end');
        self::assertNull($row['current']);
        self::assertCount(1, $this->h->jobs->created, 'no second job');

        // A job made after the claim by anything else (the wizard, the CLI) is not this launch's: busy.
        $row = $this->h->row($id);
        $this->h->schedules->write($id, (int) $row['version'], [
            'due'     => null,
            'current' => ['phase' => 'fetch', 'claimedAt' => Scheduler::iso($this->h->s->clock->now - 30), 'launch' => 'c2', 'force' => true],
        ]);
        $wizard = $this->h->jobs->seed($template, Scheduler::iso($this->h->s->clock->now));
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame('busy', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame($wizard, $row['lastLaunch']['jobId'] ?? null);
        self::assertSame(0, $this->h->jobs->steps[$wizard], 'the schedule never drives the wizard\'s job');
        self::assertNull($row['current']);
    }

    public function test_two_schedules_on_one_template_never_share_a_job(): void
    {
        // Two slow feeds that can resume: each fetch spans ticks.
        $slow = str_repeat("sku,name\n", 1) . str_repeat("A-1,Lamp\n", 150);
        $this->h->s->server->serveFile(self::URL, new FakeFile($slow, 'v1', null, 50.0));
        $this->h->s->server->serveFile(self::URL . '?b', new FakeFile($slow . "B-1,Clock\n", 'v1', null, 50.0));
        $template = $this->h->template();
        $a = $this->h->schedule($template, $this->h->s->source(self::URL, null, 'Feed A'), ['name' => 'A']);
        $b = $this->h->schedule($template, $this->h->s->source(self::URL . '?b', null, 'Feed B'), [
            'name'      => 'B',
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now - 30),
        ]);
        $this->h->jobs->chunks = 50;
        $lockA = Scheduler::lockName($a);
        $lockB = Scheduler::lockName($b);

        // Tick 1: A claims and its fetch yields.
        $this->h->lock->held[$lockB] = 'another tick';
        $this->h->scheduler->tick();
        unset($this->h->lock->held[$lockB]);
        self::assertSame('fetch', $this->h->row($a)['current']['phase'] ?? null);
        // Tick 2, while another tick holds A: B claims and its fetch yields; no job exists yet.
        $this->h->lock->held[$lockA] = 'another tick';
        $this->h->scheduler->tick();
        unset($this->h->lock->held[$lockA]);
        self::assertSame('fetch', $this->h->row($b)['current']['phase'] ?? null);
        self::assertSame([], $this->h->jobs->created);
        // Ticks while another holds B: A's fetch ends and A's job starts, after B's claim.
        $this->h->lock->held[$lockB] = 'another tick';
        for ($i = 0; $i < 3 && [] === $this->h->jobs->created; $i++) {
            $this->h->scheduler->tick();
        }
        unset($this->h->lock->held[$lockB]);
        self::assertCount(1, $this->h->jobs->created);
        self::assertSame(1, $this->h->row($a)['current']['jobId'] ?? null);
        // Ticks while another holds A: B's fetch ends while A's job runs.
        $this->h->lock->held[$lockA] = 'another tick';
        for ($i = 0; $i < 3 && null !== $this->h->row($b)['current']; $i++) {
            $this->h->scheduler->tick();
        }

        $rowB = $this->h->row($b);
        self::assertSame('busy', $rowB['lastLaunch']['outcome'] ?? null, 'B does not adopt A\'s job');
        self::assertSame(1, $rowB['lastLaunch']['jobId'] ?? null);
        self::assertNull($rowB['lastImport'], 'B\'s feed was not imported');
        self::assertNull($rowB['current']);
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_a_tick_runs_one_unit_even_when_its_budget_is_under_the_minimum(): void
    {
        // A host whose limit is 13 s or less: StepBudget::seconds() is 5, and the sweep has spent some of it.
        $this->h->budget = 4.5;
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));

        $this->h->scheduler->tick();

        self::assertNotNull($this->h->row($id)['lastLaunch'], 'a unit ran');
        self::assertCount(1, $this->h->jobs->created);
    }

    public function test_the_time_limit_is_only_ever_raised(): void
    {
        self::assertNull(Scheduler::timeLimitFor(0, 20.0), 'no limit: nothing to raise');
        self::assertSame(28, Scheduler::timeLimitFor(10, 20.0), 'a unit and the reserve');
        self::assertSame(30, Scheduler::timeLimitFor(30, 20.0), 'never below the limit the request had');
        self::assertSame(300, Scheduler::timeLimitFor(300, 4.5));
    }

    public function test_an_unexpected_error_after_the_job_is_created_keeps_the_job_driven(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->jobs->chunks = 2;
        // The write that records the job throws, once.
        $thrown = false;
        $GLOBALS['wpdb']->onUpdate = static function (string $table, array $data) use (&$thrown): void {
            if (! $thrown && str_ends_with($table, 'fluximporter_schedules') && isset($data['last_import'])) {
                $thrown = true;
                throw new \RuntimeException('The database went away');
            }
        };

        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertTrue($thrown);
        self::assertSame('failed', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame('INTERNAL_ERROR', $row['lastLaunch']['errorCode'] ?? null);
        self::assertSame(1, $row['current']['jobId'] ?? null, 'the job stays the launch\'s');
        self::assertSame('job', $row['current']['phase'] ?? null);

        $this->h->scheduler->tick();
        $GLOBALS['wpdb']->onUpdate = null;
        self::assertSame(2, $this->h->jobs->steps[1], 'the job is run to its end');
        self::assertNull($this->h->row($id)['current']);
        self::assertCount(1, $this->h->jobs->created);
        // Its launch never recorded what it imported; its end does, so the same content is skipped next time.
        $last = $this->h->row($id)['lastImport'];
        self::assertSame(1, $last['jobId'] ?? null);
        self::assertSame($this->h->jobs->created[1]['fetched']['sha256'], $last['sha256'] ?? null);
    }

    public function test_an_import_of_the_template_running_makes_the_launch_busy_before_any_fetch(): void
    {
        $this->h->s->server->on(self::URL, new FakeResponse(500, ['Content-Type' => 'text/plain'], 'down'));
        $template = $this->h->template();
        $id = $this->h->schedule($template, $this->h->s->source(self::URL));
        $wizard = $this->h->jobs->seed($template, Scheduler::iso($this->h->s->clock->now - 60));

        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertSame([], $this->h->s->server->requests, 'no fetch while the template is busy');
        self::assertSame('busy', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame($wizard, $row['lastLaunch']['jobId'] ?? null);
        self::assertSame(0, $row['launchFailures'], 'the feed error never counts');
        self::assertNull($row['due']);
        self::assertNull($row['current']);
    }

    public function test_an_unexpected_error_fails_the_launch_and_the_others_go_on(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $broken = $this->h->template('Broken');
        $fine = $this->h->template('Fine');
        $source = $this->h->s->source(self::URL);
        $a = $this->h->schedule($broken, $source, ['name' => 'A']);
        $b = $this->h->schedule($fine, $source, ['name' => 'B']);
        $this->h->jobs->onCreate = static function (string $templateId) use ($broken): void {
            if ($templateId === $broken) {
                throw new \RuntimeException('Something nobody expected');
            }
        };

        $this->h->scheduler->tick();

        $rowA = $this->h->row($a);
        self::assertSame('failed', $rowA['lastLaunch']['outcome'] ?? null);
        self::assertSame('INTERNAL_ERROR', $rowA['lastLaunch']['errorCode'] ?? null);
        self::assertSame(1, $rowA['launchFailures'], 'it counts toward the pause');
        self::assertNull($rowA['current']);
        self::assertStringContainsString('launch failed (INTERNAL_ERROR): Something nobody expected', implode("\n", $this->h->logged));
        self::assertSame('started', $this->h->row($b)['lastLaunch']['outcome'] ?? null, 'the other schedule still runs');
    }

    public function test_a_locked_schedule_is_left_to_the_tick_holding_it(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $id = $this->h->schedule($this->h->template(), $this->h->s->source(self::URL));
        $this->h->lock->held[Scheduler::lockName($id)] = 'another tick';

        $this->h->scheduler->tick();

        self::assertSame([], $this->h->jobs->created);
        self::assertSame([], $this->h->s->server->requests);
        self::assertNotNull($this->h->row($id)['due'], 'the due mark waits for the lock');
        self::assertTrue($this->h->scheduler->workLeft());
    }

    public function test_marks_missed_runs_due_once(): void
    {
        $id = $this->h->schedule($this->h->template(), 'no-such-source', [
            'sourcePin' => str_repeat('0', 64),
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now - 3 * 86400),
            'enabled'   => true,
        ]);
        $this->h->lock->held[Scheduler::lockName($id)] = 'held';
        $this->h->scheduler->tick();
        $this->h->scheduler->tick();

        $row = $this->h->row($id);
        self::assertSame(gmdate('Y-m-d\TH:i:s.000\Z', (int) $this->h->s->clock->now - 3 * 86400), $row['due']['at'] ?? null);
        self::assertSame('2023-11-15T06:00:00.000Z', $row['nextRunAt']);
    }

    public function test_marks_active_schedules_due_and_skips_paused(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $template = $this->h->template();
        $source = $this->h->s->source(self::URL);
        $other = $this->h->s->source(self::URL . '?other', null, 'Other');
        $later = ['nextRunAt' => Scheduler::iso($this->h->s->clock->now + 3600)];
        $active = $this->h->schedule($template, $source, ['name' => 'Active'] + $later);
        $paused = $this->h->schedule($this->h->template('Paused'), $source, [
            'name'    => 'Paused',
            'enabled' => false,
            'pause'   => ['reason' => 'fetch_failed', 'at' => Scheduler::iso($this->h->s->clock->now - 600)],
        ] + $later);
        $elsewhere = $this->h->schedule($this->h->template('Elsewhere'), $other, ['name' => 'Elsewhere'] + $later);
        $users = $this->h->templates->create('Users', '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'user'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['user_login' => ['type' => 'text', 'from' => 'sku']],
        ]);
        self::assertIsArray($users);
        $people = $this->h->schedule((string) $users['id'], $source, ['name' => 'People'] + $later);
        $now = Scheduler::iso($this->h->s->clock->now);

        self::assertSame(1, $this->h->scheduler->markDueSoon($source));

        $row = $this->h->row($active);
        self::assertSame(['at' => $now, 'by' => TriggerEndpoint::BY], $row['due'], 'due now, as a webhook marks it');
        self::assertSame($now, $row['lastTriggerAt']);
        self::assertNull($this->h->row($paused)['due'], 'a paused schedule is not marked');
        self::assertNull($this->h->row($elsewhere)['due'], 'only the source\'s schedules');
        self::assertNull($this->h->row($people)['due'], 'a webhook never starts a user import');
        self::assertSame(
            [[Scheduler::HOOK, ['now']]],
            array_map(static fn (array $e): array => [$e['hook'], $e['args']], $GLOBALS['wp_test_cron']),
            'a tick at once',
        );
        self::assertSame(1, $GLOBALS['wp_test_spawned_cron'] ?? 0, 'WP-Cron is woken');
        self::assertSame(0, $this->h->scheduler->markDueSoon('no-such-source'));

        $GLOBALS['wp_test_cron'] = [];
        $this->h->scheduler->tick();

        self::assertCount(1, $this->h->jobs->created, 'the tick starts the marked schedule only');
        self::assertSame('started', $this->h->row($active)['lastLaunch']['outcome'] ?? null);
        self::assertNull($this->h->row($paused)['lastLaunch']);
    }

    public function test_mark_within_60s_is_deferred_not_refused(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        $start = (int) $this->h->s->clock->now;
        $id = $this->h->schedule($this->h->template(), $source, [
            'nextRunAt'     => Scheduler::iso($start + 3600),
            'lastTriggerAt' => Scheduler::iso($start - 20),
        ]);
        $dueAt = Scheduler::iso($start + 40);

        self::assertSame(1, $this->h->scheduler->markDueSoon($source));

        $row = $this->h->row($id);
        self::assertSame($dueAt, $row['due']['notBefore'] ?? null, 'due at the last trigger plus 60 s');
        self::assertSame(TriggerEndpoint::BY, $row['due']['by'] ?? null);
        self::assertSame($dueAt, $row['lastTriggerAt'], 'the deferred mark counts as a trigger at its due time');
        self::assertSame(
            [['timestamp' => $start + 40, 'hook' => Scheduler::HOOK, 'args' => ['soon', $start + 40]]],
            $GLOBALS['wp_test_cron'],
            'a tick at that moment',
        );
        self::assertFalse($this->h->scheduler->workLeft(), 'nothing to do before then');

        $GLOBALS['wp_test_cron'] = [];
        $this->h->s->clock->advance(10);
        self::assertSame(1, $this->h->scheduler->markDueSoon($source), 'still counted');
        self::assertSame($dueAt, $this->h->row($id)['due']['notBefore'] ?? null, 'another mark never moves it later');
        $this->h->scheduler->tick();
        self::assertSame([], $this->h->jobs->created, 'not before its time');
        self::assertNotNull($this->h->row($id)['due']);

        $this->h->s->clock->now = (float) ($start + 40);
        $this->h->scheduler->tick();
        self::assertCount(1, $this->h->jobs->created, 'at its time the tick starts it');
        self::assertNull($this->h->row($id)['due']);

        // The schedule's own time passing makes a deferred mark due at once.
        $GLOBALS['wp_test_cron'] = [];
        $this->h->s->clock->advance(30);
        $this->h->scheduler->markDueSoon($source);
        $row = $this->h->row($id);
        self::assertSame(Scheduler::iso($start + 100), $row['due']['notBefore'] ?? null);
        $this->h->schedules->write($id, (int) $row['version'], ['nextRunAt' => Scheduler::iso($this->h->s->clock->now - 1)]);
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-2,Clock\n", 'v2'));
        $this->h->scheduler->tick();
        self::assertCount(2, $this->h->jobs->created, 'its cron time came, so it ran then');
    }

    public function test_mark_during_busy_run_is_deferred_to_run_end(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        $id = $this->h->schedule($this->h->template(), $source);
        $this->h->jobs->chunks = 3;
        $this->h->jobs->secondsPerStep = 15.0;
        $this->h->scheduler->tick();
        $before = $this->h->row($id);
        self::assertSame('job', $before['current']['phase'] ?? null, 'the run is busy');
        $GLOBALS['wp_test_cron'] = [];

        self::assertSame(0, $this->h->scheduler->markDueSoon($source), 'a busy schedule is not marked');

        $row = $this->h->row($id);
        self::assertNull($row['due']);
        self::assertSame($before['current'], $row['current']);
        self::assertSame($before['version'], $row['version'], 'nothing written');
        self::assertSame([], $GLOBALS['wp_test_cron']);

        // The run's end is the add-on's moment to mark it again (connectors.md §11.7, "The end-of-run re-mark").
        $remarked = [];
        add_action(Scheduler::RUN_FINISHED, function (string $sourceId, string $scheduleId, string $outcome) use (&$remarked): void {
            $remarked[] = [$scheduleId, $outcome, $this->h->scheduler->markDueSoon($sourceId)];
        }, 10, 3);
        $this->h->s->clock->advance(60);
        for ($ticks = 0; $ticks < 5 && null !== $this->h->row($id)['current']; $ticks++) {
            $this->h->scheduler->tick();
        }

        self::assertSame([[$id, 'completed', 1]], $remarked);
        $row = $this->h->row($id);
        self::assertNull($row['current']);
        self::assertSame(TriggerEndpoint::BY, $row['due']['by'] ?? null, 'marked again when the run ended');
    }

    public function test_run_finished_action_fires_with_outcome(): void
    {
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1'));
        $source = $this->h->s->source(self::URL);
        $template = $this->h->template();
        $id = $this->h->schedule($template, $source);

        $this->h->scheduler->tick();
        $this->h->dueAgain($id);
        $this->h->scheduler->tick();
        $this->h->dueAgain($id);
        $this->h->s->server->serveFile(self::URL, new FakeFile("sku,name\nA-2,Clock\n", 'v2'));
        $this->h->jobs->refuse = new JobException('job_in_progress', 'A job of this template is running', 409);
        $this->h->scheduler->tick();
        $this->h->jobs->refuse = null;
        $failing = $this->h->schedule(
            $this->h->template('Down'),
            $this->h->s->source(self::URL . '?down', 'missing', 'Down'),
            ['name' => 'Down'],
        );
        $this->h->scheduler->tick();
        $cancelled = $this->h->schedule($this->h->template('Cancelled'), $source, ['name' => 'Cancelled']);
        $this->h->jobs->endWith[count($this->h->jobs->created) + 1] = 'cancelled';
        $this->h->scheduler->tick();

        self::assertSame([
            [$source, $id, 'completed'],
            [$source, $id, 'unchanged'],
            [$source, $id, 'busy'],
            [$this->h->row($failing)['sourceId'], $failing, 'failed'],
            [$source, $cancelled, 'cancelled'],
        ], self::runsFinished());

        // A listener that throws is logged, and the tick goes on.
        add_action(Scheduler::RUN_FINISHED, static function (): void {
            throw new \RuntimeException('listener broke');
        });
        $this->h->dueAgain($id);
        $this->h->scheduler->tick();
        $row = $this->h->row($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null);
        self::assertNull($row['current'], 'the run ended');
        self::assertSame(0, $row['launchFailures'], 'not a failed launch');
        self::assertSame([$source, $id, 'completed'], array_slice(self::runsFinished(), -1)[0] ?? null);
        self::assertStringContainsString('flux_importer_run_finished failed: listener broke', implode("\n", $this->h->logged));
    }

    /**
     * Every receive case of the shared push fixtures whose marks the free core makes (`connectors.md` §11.7,
     * "Marks"): paused and busy unchanged, deferred due at the last trigger plus 60 s, marked due now.
     */
    public function test_marks_match_the_shared_push_fixtures(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/Fixtures/shared/push/receive/*.json') ?: [];
        self::assertNotEmpty($files);
        $template = $this->h->template();
        $checked = 0;
        foreach ($files as $file) {
            $case = json_decode((string) file_get_contents($file), true);
            self::assertIsArray($case);
            $marks = $case['expected']['marks'] ?? [];
            if ([] === $marks) {
                continue;
            }
            $name = basename($file, '.json');
            $now = (float) strtotime((string) $case['now']);
            $this->h->s->clock->now = $now;
            $source = $this->h->s->source(self::URL . '?' . $name, null, $name);
            $ids = [];
            foreach ($case['source']['schedules'] as $spec) {
                $fields = [
                    'name'          => $name . '/' . $spec['id'],
                    'nextRunAt'     => Scheduler::iso($now + 3600),
                    'lastTriggerAt' => $spec['lastTriggerAt'],
                ];
                if ($spec['paused']) {
                    $fields += ['enabled' => false, 'pause' => ['reason' => 'fetch_failed', 'at' => Scheduler::iso($now - 600)]];
                }
                $ids[$spec['id']] = $this->h->schedule($template, $source, $fields);
                if ($spec['busy']) {
                    $row = $this->h->row($ids[$spec['id']]);
                    $this->h->schedules->write($ids[$spec['id']], (int) $row['version'], [
                        'current' => ['phase' => 'job', 'claimedAt' => Scheduler::iso($now - 30), 'jobId' => 99],
                    ]);
                }
            }
            $before = array_map(fn (string $id): array => $this->h->row($id), $ids);

            $count = $this->h->scheduler->markDueSoon($source);

            $expected = 0;
            foreach ($marks as $mark) {
                $row = $this->h->row($ids[$mark['schedule']]);
                $label = $name . ' ' . $mark['schedule'];
                match ($mark['result']) {
                    'paused', 'busy' => self::assertSame($before[$mark['schedule']], $row, $label . ': unchanged'),
                    'deferred'       => self::assertSame(
                        [$mark['dueAt'], $mark['dueAt']],
                        [Scheduler::iso((float) strtotime((string) ($row['due']['notBefore'] ?? ''))), $row['lastTriggerAt']],
                        $label,
                    ),
                    'marked'         => self::assertSame(
                        [$mark['dueAt'], null],
                        [Scheduler::iso((float) strtotime((string) ($row['due']['at'] ?? ''))), $row['due']['notBefore'] ?? null],
                        $label,
                    ),
                };
                $expected += in_array($mark['result'], ['marked', 'deferred'], true) ? 1 : 0;
                ++$checked;
            }
            self::assertSame($expected, $count, $name . ': marked or deferred');
        }
        self::assertGreaterThanOrEqual(15, $checked);
    }

    /**
     * The `flux_importer_run_finished` actions fired so far, as `[sourceId, scheduleId, outcome]`.
     *
     * @return list<array<int, mixed>>
     */
    private static function runsFinished(): array
    {
        $fired = [];
        foreach ($GLOBALS['wp_test_calls']['do_action'] ?? [] as $call) {
            if (Scheduler::RUN_FINISHED === $call['hook']) {
                $fired[] = $call['args'];
            }
        }

        return $fired;
    }

    public function test_sweeps_old_part_files_that_no_fetch_names(): void
    {
        $staged = $this->h->s->staged;
        $orphan = $staged->partPath($staged->newPartName());
        $young = $staged->partPath($staged->newPartName());
        $named = $staged->newPartName();
        $namedPath = $staged->partPath($named);
        foreach ([$orphan, $young, $namedPath] as $file) {
            file_put_contents($file, 'partial');
        }
        $old = (int) $this->h->s->clock->now - Scheduler::PART_MAX_AGE - 1;
        touch($orphan, $old);
        touch($namedPath, $old);
        touch($young, (int) $this->h->s->clock->now - 60);
        $source = $this->h->s->source(self::URL);
        $row = $this->h->s->row($source);
        $this->h->s->sources->update($source, (int) $row['revision'], ['fetchState' => [
            'step' => 1, 'part' => $named, 'usedSeconds' => 0.0, 'force' => false, 'cursor' => null,
        ]]);

        $this->h->scheduler->tick();

        self::assertFileDoesNotExist($orphan);
        self::assertFileExists($young);
        self::assertFileExists($namedPath, 'a part file a fetch names is kept, however old');
        self::assertSame(1, $this->h->jobs->clears, 'the sweep clears idle dry runs too');
        self::assertSame(1, $this->h->jobs->prunes, 'and asks for retention (parity slice 7)');
    }
}
