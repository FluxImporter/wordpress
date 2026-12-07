<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Notifications;

use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Retention;
use FluxImporter\Notifications\NotificationRepository;
use FluxImporter\Notifications\Notifier;
use FluxImporter\Plugin;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Schedules\RunnerJobs;
use FluxImporter\Schedules\ScheduleJobs;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Run notifications on a real WordPress (WordPress Task 27; EmDash Task 31): one plain-text `wp_mail()` per recipient
 * after a scheduled run, alerts on the first failure of a kind and on the pause, every send recorded, a failed send
 * never failing the job or the schedule. Mail is captured through `pre_wp_mail`; nothing is sent.
 */
final class NotifierTest extends TestCase
{
    /** @var list<LocalHttpServer> */
    private array $feeds = [];

    private string $run = '';

    /** @var list<array{to: string, subject: string, message: string, headers: mixed}> */
    private array $mails = [];

    /** @var list<string> Recipients whose send fails, with `wp_mail_failed`'s error. */
    private array $failing = [];

    /** @var list<string> Recipients whose send throws. */
    private array $throwing = [];

    private ?\Closure $capture = null;

    /**
     * How far the clock of the schedulers `withClock()` makes runs ahead of the real one, in seconds; each send moves
     * it on by `$hang`.
     */
    private float $clock = 0.0;

    private float $hang = 0.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = 'ntf-' . bin2hex(random_bytes(4));
        $this->capture = function (mixed $sent, array $atts): bool {
            $to = (string) (is_array($atts['to']) ? implode(',', $atts['to']) : $atts['to']);
            if (in_array($to, $this->throwing, true)) {
                throw new RuntimeException('The mailer crashed');
            }
            $this->clock += $this->hang;
            $this->mails[] = [
                'to' => $to,
                'subject' => (string) $atts['subject'],
                'message' => (string) $atts['message'],
                'headers' => $atts['headers'],
            ];
            if (in_array($to, $this->failing, true)) {
                do_action('wp_mail_failed', new WP_Error('wp_mail_failed', "SMTP Error: Could not\nconnect to host."));
                return false;
            }
            return true;
        };
        add_filter('pre_wp_mail', $this->capture, 10, 2);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_wp_mail', $this->capture, 10);
        foreach ($this->feeds as $feed) {
            $feed->stop();
        }
        parent::tearDown();
    }

    public function test_summary_sent_to_each_recipient_after_scheduled_job(): void
    {
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n");
        $id = $this->dueSchedule($feed, ['notify' => [
            'recipients' => ['a@example.com', ' b@example.com '],
            'summary' => 'always',
        ]]);

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        self::assertIsArray($row);
        $jobId = (int) ($row['lastLaunch']['jobId'] ?? 0);
        self::assertSame('completed', self::jobs()->find($jobId)['status'] ?? null);
        self::assertSame(['a@example.com', 'b@example.com'], array_column($this->mails, 'to'), 'one email each');
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $subject = sprintf('Import report: %s · %s · %s', $row['name'], $site, gmdate('d M Y'));
        self::assertSame([$subject, $subject], array_column($this->mails, 'subject'));
        $text = $this->mails[0]['message'];
        self::assertStringContainsString("Summary:\n  Created: 2\n", $text);
        self::assertStringContainsString("Source: {$this->run} (127.0.0.1)\n", $text);
        self::assertStringContainsString('Next run: ', $text);
        self::assertStringContainsString(
            'Open the import: ' . admin_url('admin.php') . '?page=flux-importer&tab=jobs&job=' . $jobId,
            $text,
        );
        self::assertStringNotContainsString('/feed.csv', $text, 'never the source URL');
        self::assertStringNotContainsString('s3cr3t', $text);
        self::assertSame(['Content-Type: text/plain; charset=UTF-8'], $this->mails[0]['headers']);

        // Each send is on the job, and the run log says who was told.
        wp_set_current_user($this->owner());
        $job = $this->call('GET', '/jobs/' . $jobId)->get_data();
        self::assertSame(['a@example.com', 'b@example.com'], array_column($job['notifications'], 'to'));
        self::assertSame(['summary', 'summary'], array_column($job['notifications'], 'kind'));
        self::assertSame([true, true], array_column($job['notifications'], 'ok'));
        $log = $this->call('GET', '/schedules/' . $id . '/runs')->get_data();
        self::assertSame($jobId, $log['runs'][0]['jobId']);
        self::assertSame('completed', $log['runs'][0]['outcome']);
        self::assertSame(
            [['to' => 'a@example.com', 'ok' => true], ['to' => 'b@example.com', 'ok' => true]],
            $log['runs'][0]['notified'],
        );

        // A finalization repeated (a lost schedule write) sends nothing again.
        Plugin::getInstance()->container()->get(Notifier::class)->jobFinished($jobId);
        self::assertCount(2, $this->mails);
    }

    public function test_problems_only_skips_clean_run(): void
    {
        $feed = $this->feed("sku,name,price\n{$this->run}-1,Lamp,12\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'problems']], 'p');

        self::scheduler()->tick();

        self::assertSame('started', self::schedules()->find($id)['lastLaunch']['outcome'] ?? null);
        self::assertSame([], $this->mails, 'a clean run tells no one');

        // A record that fails makes it a problem run.
        $feed->serve("sku,name,price\n{$this->run}-1,Lamp,12\n{$this->run}-2,Clock,not a number\n");
        $this->makeDue($id);
        self::scheduler()->tick();

        $jobId = (int) (self::schedules()->find($id)['lastLaunch']['jobId'] ?? 0);
        self::assertSame(1, self::jobs()->find($jobId)['counters']['failed'] ?? null);
        self::assertCount(1, $this->mails);
        self::assertStringStartsWith('Import report: ', $this->mails[0]['subject']);
        self::assertStringContainsString("  Failed: 1\n", $this->mails[0]['message']);
        self::assertStringContainsString("Failed rows:\n  - {$this->run}-2: ", $this->mails[0]['message']);
        self::assertTrue(self::schedules()->find($id)['enabled'], 'a failed record doesn\'t pause the schedule');
    }

    public function test_too_few_records_and_source_syntax_alert(): void
    {
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n");
        $id = $this->dueSchedule($feed, [
            'minRecords' => 50,
            'notify' => ['recipients' => ['a@example.com'], 'summary' => 'off'],
        ]);

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        self::assertFalse($row['enabled']);
        self::assertSame('too_few_records', $row['pause']['reason'] ?? null, 'its own pause, not job_failed');
        self::assertCount(1, $this->mails, 'the alert goes whatever the summary setting');
        self::assertStringEndsWith(' · the source had too few records', $this->mails[0]['subject']);
        self::assertStringContainsString(
            'The source has 2 records; this import needs at least 50.',
            $this->mails[0]['message'],
        );
        self::assertStringContainsString('The schedule paused itself: the source had too few records.', $this->mails[0]['message']);
        wp_set_current_user($this->owner());
        self::assertSame(
            'the source had too few records',
            $this->call('GET', '/schedules/' . $id)->get_data()['schedule']['pause']['message'],
        );
        self::assertSame('too_few_records', $this->call('GET', '/schedules/' . $id . '/runs')->get_data()['runs'][0]['outcome']);
        wp_set_current_user(0);

        // A source the reader can't parse: one alert on the first failure, none on the same failure again, and one
        // when the third pauses the schedule.
        $broken = $this->feed("sku,name\n\"{$this->run}-1,Lamp\n");
        $syntax = $this->dueSchedule($broken, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'off']], 'b');
        $this->mails = [];
        $kinds = [];
        foreach ([1, 2, 3] as $n) {
            self::scheduler()->tick();
            $launch = self::schedules()->find($syntax)['lastLaunch'];
            self::assertSame('failed', $launch['outcome'] ?? null);
            self::assertSame('csv_syntax', $launch['sourceCode'] ?? null);
            $kinds[] = count($this->mails);
            if ($n < 3) {
                $this->makeDue($syntax);
            }
        }
        self::assertSame([1, 1, 2], $kinds);
        // Fix round 1 (M3): a streak of a source the reader can't parse pauses in words that fit it.
        self::assertSame('source_unreadable', self::schedules()->find($syntax)['pause']['reason'] ?? null);
        self::assertStringContainsString(
            'The schedule paused itself: the source could not be read several times in a row.',
            $this->mails[1]['message'],
        );
        foreach ($this->mails as $mail) {
            self::assertStringEndsWith(' · the source could not be read', $mail['subject']);
        }
        self::assertStringContainsString('(1 so far)', $this->mails[0]['message']);
        self::assertStringContainsString('The schedule paused itself: ', $this->mails[1]['message']);
        $alerts = self::notifications()->forSchedule($syntax);
        self::assertSame(['source_syntax', 'source_syntax'], array_column($alerts, 'kind'));
    }

    public function test_each_send_recorded_with_failure(): void
    {
        $this->failing = ['down@example.com'];
        $this->throwing = ['crash@example.com'];
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => [
            'recipients' => ['a@example.com', 'down@example.com', 'crash@example.com'],
            'summary' => 'always',
        ]]);

        self::scheduler()->tick();

        $row = self::schedules()->find($id);
        $jobId = (int) ($row['lastLaunch']['jobId'] ?? 0);
        self::assertSame('completed', self::jobs()->find($jobId)['status'] ?? null, 'a failed send never fails the job');
        self::assertTrue($row['enabled'], 'nor pauses the schedule');
        self::assertNull($row['current']);
        $sent = self::notifications()->forJob($jobId);
        self::assertSame(['a@example.com', 'down@example.com', 'crash@example.com'], array_column($sent, 'to'));
        self::assertSame([true, false, false], array_column($sent, 'ok'));
        self::assertArrayNotHasKey('error', $sent[0]);
        self::assertSame('SMTP Error: Could not connect to host.', $sent[1]['error'] ?? null);
        self::assertSame('The mailer crashed', $sent[2]['error'] ?? null);
        wp_set_current_user($this->owner());
        self::assertSame(
            [
                ['to' => 'a@example.com', 'ok' => true],
                ['to' => 'down@example.com', 'ok' => false],
                ['to' => 'crash@example.com', 'ok' => false],
            ],
            $this->call('GET', '/schedules/' . $id . '/runs')->get_data()['runs'][0]['notified'],
        );

        // A launch that made no job keeps its alert on the schedule, a failed send included.
        $feed->stop();
        $this->feeds = [];
        $this->makeDue($id);
        wp_set_current_user(0);
        self::scheduler()->tick();
        self::assertSame('failed', self::schedules()->find($id)['lastLaunch']['outcome'] ?? null);
        $alerts = self::notifications()->forSchedule($id);
        self::assertSame(['fetch_failed', 'fetch_failed', 'fetch_failed'], array_column($alerts, 'kind'));
        self::assertSame([true, false, false], array_column($alerts, 'ok'));
        wp_set_current_user($this->owner());
        $log = $this->call('GET', '/schedules/' . $id . '/runs')->get_data();
        self::assertSame(['a@example.com', 'down@example.com', 'crash@example.com'], array_column($log['alerts'], 'to'));
    }

    public function test_dry_run_and_wizard_jobs_never_notify(): void
    {
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'always']]);
        $row = self::schedules()->find($id);
        self::assertIsArray($row);
        // The source's fetch, as the wizard's own import reads it.
        self::scheduler()->tick();
        $this->mails = [];
        $runner = Plugin::getInstance()->container()->get(JobRunner::class);
        $source = new JobSource(JobSource::SOURCE, (string) $row['sourceId']);
        wp_set_current_user($this->owner());
        $notifier = Plugin::getInstance()->container()->get(Notifier::class);
        $made = [
            $runner->create((string) $row['templateId'], $source, [
                'dryRun' => true,
                'origin' => 'schedule',
                'scheduleId' => $id,
            ]),
            $runner->create((string) $row['templateId'], $source, [
                'origin' => 'wizard',
                'scheduleId' => $id,
                'force' => true,
            ]),
        ];
        foreach ($made as $jobId) {
            $runner->runToEnd($jobId);
            self::assertSame('completed', self::jobs()->find($jobId)['status'] ?? null);
            $notifier->jobFinished($jobId);
            $notifier->jobFinished($jobId, 'job_failed');
        }

        self::assertSame([], $this->mails);
        self::assertSame([], self::notifications()->forJob($made[0]));
        self::assertSame([], self::notifications()->forJob($made[1]));
    }

    public function test_more_than_10_recipients_refused(): void
    {
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $eleven = array_map(static fn (int $n): string => "r{$n}@example.com", range(1, 11));
        $refusals = [
            [['recipients' => $eleven, 'summary' => 'always'], 'List at most 10 recipients'],
            [['recipients' => ['a@example.com', 'not an address'], 'summary' => 'always'], '"not an address" is not an email address'],
            [['recipients' => ['a@example.com', 'A@Example.com'], 'summary' => 'always'], 'A@Example.com is listed twice'],
            [['recipients' => ['a@example.com'], 'summary' => 'weekly'], 'notify.summary is "always", "problems" or "off"'],
            [['recipients' => ['a@example.com']], 'notify is { recipients, summary }'],
            [['recipients' => [7], 'summary' => 'off'], '7 is not an email address'],
        ];
        $owner = $this->owner();
        wp_set_current_user($owner);
        foreach ($refusals as [$notify, $message]) {
            $refused = $this->createSchedule($feed, ['notify' => $notify]);
            self::assertSame(400, $refused->get_status(), $message);
            self::assertSame('invalid_options', $refused->get_data()['code'] ?? null);
            self::assertSame($message, $refused->get_data()['message'] ?? null);
        }

        $ten = array_slice($eleven, 0, 10);
        $created = $this->createSchedule($feed, ['notify' => ['recipients' => $ten, 'summary' => 'problems']]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $view = $created->get_data()['schedule'];
        self::assertSame(['recipients' => $ten, 'summary' => 'problems'], $view['notify']);

        $patch = $this->call('PATCH', '/schedules/' . $view['id'], [
            'revision' => $view['revision'],
            'notify' => ['recipients' => $eleven, 'summary' => 'off'],
        ]);
        self::assertSame(400, $patch->get_status());
        $cleared = $this->call('PATCH', '/schedules/' . $view['id'], ['revision' => $view['revision'], 'notify' => null]);
        self::assertSame(200, $cleared->get_status(), (string) wp_json_encode($cleared->get_data()));
        self::assertArrayNotHasKey('notify', $cleared->get_data()['schedule'], 'null removes it');
        self::assertNull(self::schedules()->find((string) $view['id'])['notify'] ?? null);
    }

    public function test_a_resumed_scheduled_job_notifies_when_it_ends(): void
    {
        // Fix round 1 (I1; EmDash `pump.ts` finalizes every finished schedule job): a run that failed, then an
        // administrator's Resume that finishes it, tells the recipients again.
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'always']]);
        $jobs = $this->holdingJobs();
        $scheduler = $this->withClock(60.0, $jobs);
        $jobs->hold = true;
        $scheduler->tick();
        $jobId = (int) (self::schedules()->find($id)['current']['jobId'] ?? 0);
        self::assertGreaterThan(0, $jobId, 'the launch made its job');
        // The run fails mid-way, as a transient error would end it.
        self::assertTrue(self::jobs()->update($jobId, [
            'status' => 'failed',
            'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'The database went away'],
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]));
        // On the real clock, so the alert's record is stamped now.
        self::scheduler()->tick();
        $row = self::schedules()->find($id);
        self::assertSame('job_failed', $row['pause']['reason'] ?? null);
        self::assertNull($row['current']);
        self::assertCount(1, $this->mails);
        self::assertStringStartsWith('Import problem: ', $this->mails[0]['subject']);

        // A later second: the resumed run's end is a new ending.
        sleep(1);
        wp_set_current_user($this->owner());
        self::assertSame(200, $this->call('POST', '/jobs/' . $jobId . '/resume')->get_status());
        Plugin::getInstance()->container()->get(JobRunner::class)->runToEnd($jobId);
        self::assertSame('completed', self::jobs()->find($jobId)['status'] ?? null);

        self::assertCount(2, $this->mails, 'one summary when the resumed run ends');
        self::assertStringStartsWith('Import report: ', $this->mails[1]['subject']);
        self::assertStringContainsString("  Created: 2\n", $this->mails[1]['message']);
        self::assertStringContainsString('Next run: none while the schedule is paused', $this->mails[1]['message']);
        $log = $this->call('GET', '/schedules/' . $id . '/runs')->get_data();
        self::assertSame('completed', $log['runs'][0]['outcome']);
        self::assertSame([['to' => 'a@example.com', 'ok' => true]], $log['runs'][0]['notified']);

        // The scheduler's own run never tells twice through the hook: a run it drives tells once.
        $this->mails = [];
        $other = $this->dueSchedule($feed, ['notify' => ['recipients' => ['b@example.com'], 'summary' => 'always']]);
        self::scheduler()->tick();
        self::assertSame('started', self::schedules()->find($other)['lastLaunch']['outcome'] ?? null);
        self::assertSame(['b@example.com'], array_column($this->mails, 'to'));
    }

    public function test_sends_stop_short_of_the_budget_and_never_repeat(): void
    {
        // Fix round 1 (I2): each send is recorded as it goes; a unit stops before the tick's time runs out and the
        // next finishes the rest; a request that died mid-send (its record begun, never settled) never re-sends.
        $to = ['r1@example.com', 'r2@example.com', 'r3@example.com', 'r4@example.com'];
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => $to, 'summary' => 'always']]);
        $scheduler = $this->withClock(30.0);
        $this->hang = 14.0;

        $scheduler->tick();

        $row = self::schedules()->find($id);
        $jobId = (int) ($row['current']['jobId'] ?? 0);
        self::assertGreaterThan(0, $jobId, 'the run is not recorded until every recipient is handled');
        self::assertSame('completed', self::jobs()->find($jobId)['status'] ?? null);
        self::assertSame(['r1@example.com', 'r2@example.com'], array_column($this->mails, 'to'));
        self::assertSame(['r1@example.com', 'r2@example.com'], array_column(self::notifications()->forJob($jobId), 'to'));

        // The request after it died while mailing r3: its record was begun, the send never settled.
        self::notifications()->begin($id, $jobId, 'summary', 'r3@example.com', Scheduler::iso((float) time()));
        $this->hang = 0.0;
        $scheduler->tick();

        self::assertSame(
            ['r1@example.com', 'r2@example.com', 'r4@example.com'],
            array_column($this->mails, 'to'),
            'nobody twice; the cut-short send is not retried',
        );
        $sent = self::notifications()->forJob($jobId);
        self::assertSame($to, array_column($sent, 'to'));
        self::assertSame([true, true, false, true], array_column($sent, 'ok'));
        self::assertSame('The email may not have been sent: sending was cut short', $sent[2]['error'] ?? null);
        $row = self::schedules()->find($id);
        self::assertNull($row['current'], 'the run is recorded once everyone is handled');
        self::assertSame($jobId, $row['lastImport']['jobId'] ?? null);

        // Ticks after it send nothing more.
        $this->makeDue($id);
        $scheduler->tick();
        self::assertCount(3, $this->mails);
    }

    public function test_the_run_ends_when_the_mailer_always_hangs(): void
    {
        // Fix round 1 (I2): every send outlasts the tick, yet each tick gets one further, and the run ends.
        $to = ['r1@example.com', 'r2@example.com', 'r3@example.com'];
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => $to, 'summary' => 'always']]);
        $scheduler = $this->withClock(20.0);
        $this->hang = 90.0;
        $current = [];
        foreach ([1, 2, 3] as $tick) {
            $scheduler->tick();
            $current[] = null !== self::schedules()->find($id)['current'];
        }

        self::assertSame([true, true, false], $current, 'one recipient a tick, then the run ends');
        self::assertSame($to, array_column($this->mails, 'to'));
        self::assertTrue(self::schedules()->find($id)['enabled']);
    }

    public function test_an_admins_cancel_sends_the_summary_only(): void
    {
        // Fix round 1 (M1; EmDash's cancel route pauses first, so `finalize` sends no pause alert): the schedule
        // pauses `cancelled`, and the recipients get the summary they asked for, not an alert.
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'always']]);
        $jobs = $this->holdingJobs();
        $scheduler = $this->withClock(60.0, $jobs);
        $jobs->hold = true;
        $scheduler->tick();
        $jobId = (int) (self::schedules()->find($id)['current']['jobId'] ?? 0);
        wp_set_current_user($this->owner());
        self::assertSame(200, $this->call('POST', '/jobs/' . $jobId . '/cancel')->get_status());
        wp_set_current_user(0);
        $jobs->hold = false;

        $scheduler->tick();

        $row = self::schedules()->find($id);
        self::assertSame('cancelled', $row['pause']['reason'] ?? null);
        self::assertCount(1, $this->mails);
        self::assertStringStartsWith('Import report: ', $this->mails[0]['subject']);
        self::assertStringNotContainsString('paused itself', $this->mails[0]['message']);
        self::assertStringContainsString('Next run: none while the schedule is paused', $this->mails[0]['message']);
    }

    public function test_a_crashed_step_alerts_the_pause(): void
    {
        // Fix round 1 (M4): a job step that throws pauses the schedule `job_failed`, and that pause is told.
        $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n");
        $id = $this->dueSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'off']]);
        $jobs = $this->holdingJobs();
        $scheduler = $this->withClock(60.0, $jobs);
        $jobs->hold = true;
        $scheduler->tick();
        $jobs->hold = false;
        $jobs->crash = true;

        $scheduler->tick();

        $row = self::schedules()->find($id);
        self::assertSame('job_failed', $row['pause']['reason'] ?? null);
        self::assertCount(1, $this->mails);
        self::assertStringEndsWith(' · the schedule paused', $this->mails[0]['subject']);
        self::assertStringContainsString('The schedule paused itself: an import it ran failed.', $this->mails[0]['message']);
        $scheduler->tick();
        self::assertCount(1, $this->mails, 'told once');
    }

    public function test_email_words_are_translated(): void
    {
        // Fix round 1 (M2): the pause reason, the plurals, the setting's refusals and the send error are the site's
        // language.
        $translate = static function (string $translation, string $text, string $domain): string {
            return 'flux-importer' === $domain ? '[' . $text . ']' : $translation;
        };
        $plural = static function (string $translation, string $single, string $plural, int $n, string $domain): string {
            return 'flux-importer' === $domain ? '[' . (1 === $n ? $single : $plural) . ']' : $translation;
        };
        add_filter('gettext', $translate, 10, 3);
        add_filter('ngettext', $plural, 10, 5);
        try {
            $this->throwing = [];
            $this->failing = ['down@example.com'];
            $feed = $this->feed("sku,name\n{$this->run}-1,Lamp\n{$this->run}-2,Clock\n");
            $id = $this->dueSchedule($feed, [
                'minRecords' => 50,
                'notify' => ['recipients' => ['a@example.com', 'down@example.com'], 'summary' => 'off'],
            ]);
            self::scheduler()->tick();
            $text = $this->mails[0]['message'];
            self::assertStringContainsString('[the source had too few records]', $text);
            $jobId = (int) (self::schedules()->find($id)['lastLaunch']['jobId'] ?? 0);
            $failed = self::notifications()->forJob($jobId)[1];
            self::assertFalse($failed['ok']);

            wp_set_current_user($this->owner());
            $refused = $this->createSchedule($feed, ['notify' => ['recipients' => ['a@example.com'], 'summary' => 'weekly']]);
            self::assertSame('[notify.summary is "always", "problems" or "off"]', $refused->get_data()['message'] ?? null);
        } finally {
            remove_filter('gettext', $translate, 10);
            remove_filter('ngettext', $plural, 10);
        }
    }

    /**
     * A template, a URL source on `$feed` and a schedule saved by an administrator with `$extra`, due now.
     *
     * @param array<string, mixed> $extra
     */
    private function dueSchedule(LocalHttpServer $feed, array $extra, string $suffix = ''): string
    {
        wp_set_current_user($this->owner());
        $created = $this->createSchedule($feed, $extra, $suffix);
        wp_set_current_user(0);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $this->makeDue($id);

        return $id;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function createSchedule(LocalHttpServer $feed, array $extra, string $suffix = ''): WP_REST_Response
    {
        $name = $this->run . $suffix . '-' . bin2hex(random_bytes(2));
        $templates = new TemplateRepository($GLOBALS['wpdb']);
        $template = $templates->findByName($this->run . $suffix) ?? $templates->create($this->run . $suffix, '', [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']]
                + ('p' === $suffix ? ['meta:price' => ['type' => 'number', 'from' => 'price']] : []),
        ]);
        self::assertIsArray($template);
        $sources = Plugin::getInstance()->container()->get(SourceRepository::class);
        $source = $sources->findByName($this->run . $suffix) ?? $sources->create([
            'name' => $this->run . $suffix,
            'url'  => 'http://127.0.0.1:' . $feed->port . '/feed.csv?token=s3cr3t',
        ]);
        self::assertIsArray($source);

        return $this->call('POST', '/schedules', [
            'name'             => $name,
            'templateId'       => $template['id'],
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ] + $extra);
    }

    private function feed(string $body): LocalHttpServer
    {
        $feed = LocalHttpServer::start($body, ['Content-Type' => 'text/csv']);
        $this->feeds[] = $feed;

        return $feed;
    }

    private function makeDue(string $id): void
    {
        $row = self::schedules()->find($id);
        self::assertIsArray($row);
        $patch = ['nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60)];
        self::assertNotNull(self::schedules()->write($id, (int) $row['version'], $patch));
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

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }

    /**
     * A scheduler on this test's clock (the real one plus `$this->clock`, moved on by `$hang` at each send) with a
     * tick of `$budget` seconds, over `$jobs` or held-free jobs on the real runner.
     */
    private function withClock(float $budget, ?ScheduleJobs $jobs = null): Scheduler
    {
        $c = Plugin::getInstance()->container();
        $this->clock = 0.0;
        $now = fn (): float => microtime(true) + $this->clock;
        $notifier = new Notifier(
            $c->get(ScheduleRepository::class),
            $c->get(JobRepository::class),
            $c->get(RecordRepository::class),
            $c->get(SourceRepository::class),
            $c->get(NotificationRepository::class),
            $now,
        );

        return new Scheduler(
            $c->get(ScheduleRepository::class),
            $c->get(TemplateRepository::class),
            $c->get(SourceRepository::class),
            $c->get(FetchRunner::class),
            $c->get(StagedFiles::class),
            $jobs ?? $this->holdingJobs(),
            $c->get(OptionLock::class),
            $now,
            static fn (): float => $budget,
            static function (string $line): void {
            },
            $notifier,
        );
    }

    private static function runnerJobs(): RunnerJobs
    {
        $c = Plugin::getInstance()->container();

        return new RunnerJobs($c->get(JobRunner::class), $c->get(JobRepository::class), $c->get(Retention::class));
    }

    /**
     * The real runner's jobs, whose step can be held (`hold`: the job waits, as a tick out of time leaves it) or made
     * to throw (`crash`).
     */
    private function holdingJobs(): ScheduleJobs
    {
        $inner = self::runnerJobs();
        // A held step spends the tick, as a step that ran out of time would.
        $wait = function (): void {
            $this->clock += 1000.0;
        };

        return new class ($inner, $wait) implements ScheduleJobs {
            public bool $hold = false;

            public bool $crash = false;

            public function __construct(private readonly RunnerJobs $inner, private readonly \Closure $wait)
            {
            }

            public function create(string $templateId, JobSource $source, array $options): int
            {
                return $this->inner->create($templateId, $source, $options);
            }

            public function step(int $jobId, float $seconds): ?string
            {
                if ($this->crash) {
                    throw new RuntimeException('The step crashed');
                }

                if ($this->hold) {
                    ($this->wait)();
                    return 'created';
                }

                return $this->inner->step($jobId, $seconds);
            }

            public function active(string $templateId): ?array
            {
                return $this->inner->active($templateId);
            }

            public function fetched(int $jobId): ?array
            {
                return $this->inner->fetched($jobId);
            }

            public function verdict(int $jobId): ?string
            {
                return $this->inner->verdict($jobId);
            }

            public function clearDryRuns(): void
            {
                $this->inner->clearDryRuns();
            }

            public function prune(float $seconds): void
            {
            }

            public function stepRollbacks(float $seconds): bool
            {
                return false;
            }

            public function waiting(): array
            {
                return ['rollbacks' => false, 'retention' => false];
            }
        };
    }

    private static function scheduler(): Scheduler
    {
        return Plugin::getInstance()->container()->get(Scheduler::class);
    }

    private static function schedules(): ScheduleRepository
    {
        return Plugin::getInstance()->container()->get(ScheduleRepository::class);
    }

    private static function jobs(): JobRepository
    {
        return Plugin::getInstance()->container()->get(JobRepository::class);
    }

    private static function notifications(): NotificationRepository
    {
        return Plugin::getInstance()->container()->get(NotificationRepository::class);
    }
}
