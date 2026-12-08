<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Plugin;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeScheduleJobs;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;
use WP_REST_Request;

/**
 * Schedules on a real WordPress (spec C5-C12, Review Focus 4): WP-Cron's tick, the runner's jobs, real users and the
 * options-row lock, with the feed on a local web server (wp-env is a `local` environment, so it may be fetched).
 */
final class SchedulerTest extends TestCase
{
    private ?LocalHttpServer $feed = null;

    private string $run = '';

    /** @var list<callable(): void> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = 'sch-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        foreach (array_reverse($this->cleanup) as $undo) {
            $undo();
        }
        parent::tearDown();
    }

    public function test_concurrent_ticks_start_one_job(): void
    {
        global $wpdb;
        // The ticks run in other processes, which see only what is committed: this test commits, and undoes it all.
        $wpdb->query('COMMIT');
        $wpdb->query('SET autocommit = 1');
        $this->cleanup[] = fn () => $this->removeCommitted();
        // A slow answer widens the window in which both ticks are inside a launch.
        $this->feed = LocalHttpServer::start($this->csv(), ['Content-Type' => 'text/csv'], 400);
        [$id, $templateId] = $this->dueSchedule();

        $at = microtime(true) + 2.0;
        $code = sprintf(
            '$_SERVER["HTTP_HOST"] = %s; require %s; time_sleep_until(%F); do_action(%s); echo "ticked";',
            // The suite's host: on a multisite install, the network's, without which WordPress can't pick the site.
            var_export($_SERVER['HTTP_HOST'] ?? 'localhost', true),
            var_export(self::wpLoad(), true),
            $at,
            var_export(Scheduler::HOOK, true),
        );
        $children = [];
        foreach ([1, 2] as $n) {
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $children[$n] = [$process, $pipes];
        }
        foreach ($children as $n => [$process, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), "tick {$n}: {$out}{$err}");
            self::assertStringEndsWith('ticked', $out, "tick {$n}: {$err}");
        }

        $jobs = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s",
            $templateId,
        ));
        self::assertCount(1, $jobs, 'two ticks at once start one job');
        self::assertSame(2, $this->postCount(), 'each record is written once');
        $row = self::schedules()->find($id);
        self::assertSame('started', $row['lastLaunch']['outcome'] ?? null);
        self::assertSame((int) $jobs[0], $row['lastLaunch']['jobId'] ?? null);
        self::assertNull($row['current']);
        self::assertNull($row['due']);
        self::assertFalse(get_option(Scheduler::lockName($id)), 'the lock is released');
    }

    public function test_skips_unchanged_source(): void
    {
        $this->feed = LocalHttpServer::start($this->csv(), ['Content-Type' => 'text/csv']);
        [$id] = $this->dueSchedule();
        $scheduler = self::scheduler();

        $scheduler->tick();
        $first = self::schedules()->find($id);
        self::assertSame('started', $first['lastLaunch']['outcome'] ?? null);
        self::assertSame(2, $this->postCount());

        $this->makeDue($id);
        $scheduler->tick();
        $second = self::schedules()->find($id);
        self::assertSame('unchanged', $second['lastLaunch']['outcome'] ?? null);
        self::assertSame($first['lastImport'], $second['lastImport'], 'no job, so nothing new to remember');

        // Run now with force runs it anyway.
        wp_set_current_user($this->owner());
        $queued = $this->call('POST', '/schedules/' . $id . '/run', ['force' => true]);
        self::assertSame(200, $queued->get_status(), (string) wp_json_encode($queued->get_data()));
        self::assertSame(['at' => $queued->get_data()['schedule']['due']['at'], 'force' => true], $queued->get_data()['schedule']['due']);
        wp_set_current_user(0);
        $scheduler->tick();
        $forced = self::schedules()->find($id);
        self::assertSame('started', $forced['lastLaunch']['outcome'] ?? null);
        self::assertNotSame($first['lastLaunch']['jobId'], $forced['lastLaunch']['jobId']);
        self::assertSame(2, $this->postCount(), 'the forced run updates the same posts');
    }

    public function test_pauses_after_three_failed_launches(): void
    {
        // Relay's 401 for a request without its token: a failed fetch, which is transient.
        $this->feed = LocalHttpServer::start($this->csv(), ['Content-Type' => 'text/csv'], 0, 0, ['X-Relay-Token', 'secret']);
        [$id] = $this->dueSchedule();
        $scheduler = self::scheduler();

        foreach ([1, 2, 3] as $n) {
            $scheduler->tick();
            $row = self::schedules()->find($id);
            self::assertSame('failed', $row['lastLaunch']['outcome'] ?? null);
            self::assertSame('HTTP_ERROR', $row['lastLaunch']['errorCode'] ?? null);
            self::assertSame($n, $row['launchFailures']);
            if ($n < 3) {
                self::assertTrue($row['enabled']);
                $this->makeDue($id);
            }
        }
        self::assertFalse($row['enabled']);
        self::assertSame('fetch_failed', $row['pause']['reason'] ?? null);
        self::assertNull($row['nextRunAt']);

        $this->makeDue($id);
        $scheduler->tick();
        self::assertSame(3, self::schedules()->find($id)['launchFailures'], 'a paused schedule is not launched');

        wp_set_current_user($this->owner());
        $view = $this->call('GET', '/schedules/' . $id)->get_data()['schedule'];
        self::assertSame('the feed could not be fetched several times in a row', $view['pause']['message']);
    }

    public function test_runs_as_owner_and_pauses_when_owner_loses_capability(): void
    {
        $this->feed = LocalHttpServer::start($this->csv(), ['Content-Type' => 'text/csv']);
        [$id] = $this->dueSchedule();
        $owner = $this->owner();
        $seen = [];
        $listener = static function () use (&$seen): void {
            $seen[] = get_current_user_id();
        };
        add_action(Hooks::RECORD_WRITTEN, $listener);
        add_action(Hooks::JOB_FINISHED, $listener);
        $this->cleanup[] = static function () use ($listener): void {
            remove_action(Hooks::RECORD_WRITTEN, $listener);
            remove_action(Hooks::JOB_FINISHED, $listener);
        };

        self::scheduler()->tick();

        self::assertNotSame([], $seen);
        self::assertSame([$owner], array_values(array_unique($seen)), 'the job runs as the user who scheduled it');
        self::assertSame(0, get_current_user_id(), 'WP-Cron\'s nobody again afterwards');

        (new \WP_User($owner))->set_role('subscriber');
        $this->makeDue($id);
        self::scheduler()->tick();
        $row = self::schedules()->find($id);
        self::assertFalse($row['enabled']);
        self::assertSame('creator_gone', $row['pause']['reason'] ?? null);
        self::assertSame('CREATOR_GONE', $row['lastLaunch']['errorCode'] ?? null);
        wp_set_current_user(1);
        $view = $this->call('GET', '/schedules/' . $id)->get_data()['schedule'];
        self::assertSame(
            'the person who turned it on can no longer manage the site (manage_options)',
            $view['pause']['message'],
        );
    }

    public function test_continues_work_across_ticks_within_step_budget(): void
    {
        $this->feed = LocalHttpServer::start($this->csv(), ['Content-Type' => 'text/csv']);
        [$id] = $this->dueSchedule();
        $clock = new FakeClock((float) time());
        $c = Plugin::getInstance()->container();
        $jobs = new FakeScheduleJobs($clock, 5, 8.0, static function (JobSource $source) use ($c): ?array {
            $fetch = $c->get(SourceRepository::class)->find($source->id)['lastFetch'] ?? null;
            $path = $fetch instanceof LastFetch ? $c->get(StagedFiles::class)->path($fetch->stagedId) : null;

            return null === $path || ! $fetch instanceof LastFetch
                ? null
                : ['path' => $path, 'sha256' => $fetch->sha256, 'stagedId' => $fetch->stagedId];
        });
        $scheduler = new Scheduler(
            self::schedules(),
            $c->get(TemplateRepository::class),
            $c->get(SourceRepository::class),
            $c->get(FetchRunner::class),
            $c->get(StagedFiles::class),
            $jobs,
            $c->get(OptionLock::class),
            $clock->reader(),
            static fn (): float => 20.0,
        );
        $start = $clock->now;

        $scheduler->tick();

        // Chunks start at 0 and 8 s and are given the 20 and 12 s left; at 16 s, 4 s is too little for another.
        self::assertSame([20.0, 12.0], $jobs->budgets);
        self::assertSame(2, $jobs->steps[1]);
        self::assertSame('job', self::schedules()->find($id)['current']['phase'] ?? null);
        self::assertSame((int) $clock->now + Scheduler::CONTINUE_SECONDS, wp_next_scheduled(Scheduler::HOOK, ['continue']));
        self::assertLessThanOrEqual($start + 20.0, $clock->now, 'one StepBudget of work, never more');

        // WP-Cron removes the event before it runs it.
        foreach ([4, 5] as $steps) {
            wp_clear_scheduled_hook(Scheduler::HOOK, ['continue']);
            $scheduler->tick();
            self::assertSame($steps, $jobs->steps[1]);
        }

        self::assertNull(self::schedules()->find($id)['current']);
        self::assertFalse(wp_next_scheduled(Scheduler::HOOK, ['continue']), 'no work left, no continuation');
        self::assertNotFalse(wp_next_scheduled(Scheduler::HOOK), 'the five-minute tick stays');
    }

    /**
     * A template, a URL source on the local feed and a schedule saved by an administrator, due now.
     *
     * @return array{0: string, 1: string} The schedule's id and the template's.
     */
    private function dueSchedule(): array
    {
        $owner = $this->owner();
        $template = (new TemplateRepository($GLOBALS['wpdb']))->create($this->run, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);
        self::assertIsArray($template);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => $this->run,
            'url'  => 'http://127.0.0.1:' . $this->feed?->port . '/feed.csv',
        ]);
        self::assertIsArray($source);

        wp_set_current_user($owner);
        $created = $this->call('POST', '/schedules', [
            'name'             => $this->run,
            'templateId'       => $template['id'],
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ]);
        wp_set_current_user(0);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $this->makeDue($id);

        return [$id, (string) $template['id']];
    }

    private function makeDue(string $id): void
    {
        $row = self::schedules()->find($id);
        self::assertIsArray($row);
        self::assertNotNull(self::schedules()->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]));
    }

    private function owner(): int
    {
        $user = get_user_by('login', $this->run);
        if (false !== $user) {
            return $user->ID;
        }
        $id = wp_insert_user([
            'user_login' => $this->run,
            'user_pass'  => wp_generate_password(),
            'user_email' => $this->run . '@example.com',
            'role'       => 'administrator',
        ]);
        if (! is_int($id)) {
            throw new RuntimeException('The owner was not created');
        }

        return $id;
    }

    private function csv(): string
    {
        return "sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n";
    }

    private function postCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            '_flux_importer_key',
            $wpdb->esc_like($this->run) . '%',
        ));
    }

    /**
     * Deletes what the concurrent test committed: its posts, job, schedule, template, source, owner and files.
     */
    private function removeCommitted(): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            '_flux_importer_key',
            $wpdb->esc_like($this->run) . '%',
        ));
        foreach ($ids as $post) {
            wp_delete_post((int) $post, true);
        }
        $template = (new TemplateRepository($wpdb))->findByName($this->run);
        if (null !== $template) {
            $jobs = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s",
                $template['id'],
            ));
            foreach ($jobs as $job) {
                $wpdb->delete($wpdb->prefix . 'fluximporter_records', ['job_id' => (int) $job]);
                $wpdb->delete($wpdb->prefix . 'fluximporter_journal', ['job_id' => (int) $job]);
                $wpdb->delete($wpdb->prefix . 'fluximporter_jobs', ['id' => (int) $job]);
            }
            $wpdb->delete($wpdb->prefix . 'fluximporter_templates', ['id' => $template['id']]);
        }
        $schedule = self::schedules()->findByName($this->run);
        if (null !== $schedule) {
            $wpdb->delete($wpdb->prefix . 'fluximporter_schedules', ['id' => $schedule['id']]);
            delete_option(Scheduler::lockName((string) $schedule['id']));
        }
        $sources = Plugin::getInstance()->container()->get(SourceRepository::class);
        $source = $sources->findByName($this->run);
        if (null !== $source) {
            $fetch = $source['lastFetch'];
            if (null !== $fetch) {
                StagedFiles::forSite()->delete($fetch->stagedId);
            }
            $wpdb->delete($wpdb->prefix . 'fluximporter_sources', ['id' => $source['id']]);
        }
        // The ticks ran `init`, which schedules the recurring tick if it is missing, and the one that found the other
        // busy left a continuation: both were committed. The continuation goes; the recurring tick stays.
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('cron', 'options');
        wp_clear_scheduled_hook(Scheduler::HOOK, ['continue']);
        $user = get_user_by('login', $this->run);
        if (false !== $user) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($user->ID);
        }
    }

    private static function scheduler(): Scheduler
    {
        return Plugin::getInstance()->container()->get(Scheduler::class);
    }

    private static function schedules(): ScheduleRepository
    {
        return Plugin::getInstance()->container()->get(ScheduleRepository::class);
    }

    private static function wpLoad(): string
    {
        return getenv('FLUX_IMPORTER_WP_LOAD') ?: '/var/www/html/wp-load.php';
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): \WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }
}
