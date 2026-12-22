<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Api\Endpoints\SchedulesEndpoint;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordPlanner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Revert;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Plugin;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * `minRecords` on a real WordPress (EmDash Task 30; spec "Platform notes", item 2): before any write, the job counts
 * the records the template's filter keeps; below the minimum it fails with `TOO_FEW_RECORDS`, writes nothing and skips
 * the missing phase. A dry run reports the same, and a schedule passes its setting to each job.
 */
final class MinRecordsTest extends TestCase
{
    use JobFixtures;

    private const TOO_FEW = 'The source has 3 records; this import needs at least 50';

    private ?LocalHttpServer $feed = null;

    /** @var list<int> */
    private array $removed = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        add_action(Hooks::RECORD_REMOVED, [$this, 'listen'], 10, 2);
    }

    protected function tearDown(): void
    {
        remove_action(Hooks::RECORD_REMOVED, [$this, 'listen'], 10);
        $this->feed?->stop();
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function listen(int $id): void
    {
        $this->removed[] = $id;
    }

    private static function csv(string $prefix, int ...$numbers): string
    {
        $csv = "sku,name,price\n";
        foreach ($numbers as $n) {
            $csv .= sprintf("%s%d,Item %d,%d\n", $prefix, $n, $n, $n);
        }

        return $csv;
    }

    /**
     * A real run, as the CLI makes one, stepped to its end.
     *
     * @param  array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function realRun(string $templateId, string $csv, array $options): array
    {
        $id = self::runner()->create(
            $templateId,
            new JobSource(JobSource::FILE, $this->tempFile($csv)),
            ['origin' => 'cli'] + $options,
        );

        return self::runner()->runToEnd($id);
    }

    public function test_job_below_min_records_fails_too_few_records_and_writes_nothing(): void
    {
        $templateId = $this->saveTemplate('Min records');
        $job = $this->realRun($templateId, self::csv('MR', 1, 2, 3), ['minRecords' => 50]);
        self::assertSame('failed', $job['status']);
        self::assertSame(['code' => 'TOO_FEW_RECORDS', 'message' => self::TOO_FEW], $job['error']);
        self::assertSame([50, 0], [$job['minRecords'], $job['read']], 'the count moves no cursor');
        self::assertSame([], array_filter($job['counters']), 'nothing is counted as written');
        self::assertSame([], self::rows((int) $job['id']), 'no record row is written');
        foreach ([1, 2, 3] as $n) {
            self::assertSame([], self::postsFor('MR' . $n), 'no post is written');
        }

        // Resumed, the same file fails the same way.
        self::runner()->transition((int) $job['id'], 'resume');
        $again = self::runner()->runToEnd((int) $job['id']);
        self::assertSame(['failed', self::TOO_FEW], [$again['status'], $again['error']['message'] ?? null]);
        self::assertSame([], self::postsFor('MR1'));

        // At the minimum the run goes on, and imports every record.
        $enough = $this->realRun($templateId, self::csv('MR', 1, 2, 3), ['minRecords' => 3]);
        self::assertSame(['completed', 3, null], [$enough['status'], $enough['counters']['created'], $enough['error']]);
        self::assertCount(1, self::postsFor('MR2'));

        // Without the option nothing is counted, and the job shows none.
        $none = $this->realRun($templateId, self::csv('MR', 4), []);
        self::assertSame(['completed', null], [$none['status'], $none['minRecords']]);
    }

    public function test_count_is_of_the_records_the_filter_keeps(): void
    {
        $template = self::postsTemplate();
        $template['source'] = ['format' => 'csv', 'filter' => '$number(price) > 1'];
        $templateId = $this->saveTemplate('Min records filtered', $template);
        // Three rows, one the filter drops and one the reader can't read (a fourth cell): two count.
        $csv = self::csv('MF', 1, 2, 3) . "MF4,Item 4,4,extra\n";
        $job = $this->realRun($templateId, $csv, ['minRecords' => 3]);
        self::assertSame(
            ['TOO_FEW_RECORDS', 'The source has 2 records; this import needs at least 3'],
            [$job['error']['code'] ?? null, $job['error']['message'] ?? null],
        );
        self::assertSame([], self::postsFor('MF2'));

        $ok = $this->realRun($templateId, $csv, ['minRecords' => 2]);
        self::assertSame('completed', $ok['status']);
        self::assertSame([2, 1, 1], [$ok['counters']['created'], $ok['counters']['filtered'], $ok['counters']['failed']]);
    }

    public function test_missing_phase_not_run_below_min_records(): void
    {
        $template = ['rules' => ['owner' => 'shop-min', 'missing' => ['action' => 'trash', 'maxPercent' => 100]]]
            + self::postsTemplate();
        $templateId = $this->saveTemplate('Min records missing', $template);
        $this->import($templateId, $this->upload(self::csv('MM', 1, 2, 3, 4)));
        $owned = array_map(static fn (int $n): int => self::postFor('MM' . $n)->ID, [1, 2, 3, 4]);

        // One record, at most 100% may go missing, but the run needs two: it fails before the phase.
        $job = $this->realRun($templateId, self::csv('MM', 1), ['minRecords' => 2]);
        self::assertSame(['failed', 'TOO_FEW_RECORDS'], [$job['status'], $job['error']['code'] ?? null]);
        self::assertNull($job['missing'], 'the missing phase never starts');
        foreach ($owned as $id) {
            self::assertSame('publish', get_post_status($id), 'nothing is removed');
        }
        self::assertSame([], $this->removed, 'and nothing is announced');

        // An empty file (the header alone) fails too, and removes nothing.
        $empty = $this->realRun($templateId, "sku,name,price\n", ['minRecords' => 1]);
        self::assertSame(
            ['failed', 'The source has 0 records; this import needs at least 1'],
            [$empty['status'], $empty['error']['message'] ?? null],
        );
        self::assertSame('publish', get_post_status($owned[3]));
    }

    public function test_dry_run_reports_too_few_records(): void
    {
        $templateId = $this->saveTemplate('Min records dry run');
        $fileId = $this->upload(self::csv('MD', 1, 2, 3));
        $created = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId'     => $fileId,
            'dryRun'     => true,
            'minRecords' => 50,
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        self::assertSame(50, $created->get_data()['minRecords']);
        $dry = $this->drive((int) $created->get_data()['id']);
        self::assertSame('failed', $dry['status']);
        self::assertSame(['code' => 'TOO_FEW_RECORDS', 'message' => self::TOO_FEW], $dry['error']);
        self::assertSame([], self::rows((int) $dry['id']), 'nothing is planned');
        $start = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame([409, 'dry_run_incomplete'], [$start->get_status(), $start->get_data()['code'] ?? null]);

        // Enough records: the dry run plans them, and its real run counts again and imports them.
        $ok = $this->dryRun($templateId, $fileId, ['minRecords' => 3]);
        self::assertSame(['completed', 3], [$ok['status'], $ok['counters']['created']]);
        $started = $this->call('POST', '/jobs/' . $ok['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));
        self::assertSame(3, $started->get_data()['minRecords'], 'the real run keeps the dry run\'s minimum');
        $real = $this->drive((int) $started->get_data()['id']);
        self::assertSame(['completed', 3], [$real['status'], $real['counters']['created']]);

        foreach ([0, 1000001, 2.5, '50', true] as $invalid) {
            $refused = $this->call('POST', '/jobs', [
                'templateId' => $templateId,
                'fileId'     => $fileId,
                'dryRun'     => true,
                'minRecords' => $invalid,
            ]);
            self::assertSame(
                [400, 'invalid_options', 'minRecords must be a whole number from 1 to 1,000,000'],
                [$refused->get_status(), $refused->get_data()['code'] ?? null, $refused->get_data()['message'] ?? null],
                var_export($invalid, true),
            );
        }
    }

    public function test_schedule_passes_min_records_to_its_job(): void
    {
        $this->feed = LocalHttpServer::start(self::csv('MS', 1, 2, 3), ['Content-Type' => 'text/csv']);
        $templateId = $this->saveTemplate('Min records schedule');
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Min records feed',
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        $body = [
            'name'             => 'Min records schedule',
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $source['id'],
            'cron'             => '0 6 * * *',
        ];
        foreach ([0, 1000001, '5', null] as $invalid) {
            $refused = $this->call('POST', '/schedules', $body + ['minRecords' => $invalid]);
            self::assertSame(
                [400, 'invalid_options', 'minRecords must be a whole number from 1 to 1,000,000'],
                [$refused->get_status(), $refused->get_data()['code'] ?? null, $refused->get_data()['message'] ?? null],
                var_export($invalid, true),
            );
        }
        $created = $this->call('POST', '/schedules', $body + ['minRecords' => 50]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $schedule = $created->get_data()['schedule'];
        self::assertSame(50, $schedule['minRecords']);
        $id = (string) $schedule['id'];
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);

        $this->makeDue($schedules, $id);
        Plugin::getInstance()->container()->get(Scheduler::class)->tick();
        $row = $schedules->find($id);
        self::assertIsArray($row);
        $job = self::runner()->get((int) ($row['lastLaunch']['jobId'] ?? 0));
        self::assertIsArray($job);
        self::assertSame(['failed', 50], [$job['status'], $job['minRecords']]);
        self::assertSame(['code' => 'TOO_FEW_RECORDS', 'message' => self::TOO_FEW], $job['error']);
        self::assertSame([], self::postsFor('MS1'), 'the scheduled run writes nothing');
        self::assertNull($row['lastImport'], 'the same feed runs again once the cause is fixed');

        // Not a move: the setting changes without arming the schedule again, and null removes it.
        $lower = $this->call('PATCH', '/schedules/' . $id, ['revision' => (int) $row['revision'], 'minRecords' => 3]);
        self::assertSame(200, $lower->get_status(), (string) wp_json_encode($lower->get_data()));
        self::assertSame(3, $lower->get_data()['schedule']['minRecords']);
        $bad = $this->call('PATCH', '/schedules/' . $id, ['revision' => (int) $row['revision'] + 1, 'minRecords' => 0]);
        self::assertSame([400, 'invalid_options'], [$bad->get_status(), $bad->get_data()['code'] ?? null]);
        $cleared = $this->call('PATCH', '/schedules/' . $id, ['revision' => (int) $row['revision'] + 1, 'minRecords' => null]);
        self::assertSame(200, $cleared->get_status(), (string) wp_json_encode($cleared->get_data()));
        self::assertArrayNotHasKey('minRecords', $cleared->get_data()['schedule'], 'shown only when set');
        self::assertNull($schedules->find($id)['minRecords'] ?? null);
        self::assertArrayNotHasKey('minRecords', SchedulesEndpoint::view((array) $schedules->find($id)));
    }

    public function test_count_stops_at_the_step_budget_and_resumes(): void
    {
        $templateId = $this->saveTemplate('Min records steps');
        // Each look at the clock costs a second: a three-second step reads a few records only.
        $now = (float) time();
        $runner = self::runnerWithClock(static function () use (&$now): float {
            $now += 1.0;
            return $now;
        });
        $id = $runner->create(
            $templateId,
            new JobSource(JobSource::FILE, $this->tempFile(self::csv('MB', ...range(1, 12)))),
            ['origin' => 'cli', 'minRecords' => 10],
        );

        $first = $runner->step($id, 3.0);
        self::assertTrue($first->more, 'the count did not finish in one step');
        $stored = Plugin::getInstance()->container()->get(JobRepository::class)->find($id);
        self::assertIsArray($stored);
        $counted = (int) ($stored['stats']['counted']['records'] ?? -1);
        self::assertGreaterThan(0, $counted, 'the count saves its place');
        self::assertLessThan(10, $counted);
        self::assertSame(0, (int) $stored['cursor']['seq'], 'no record is imported before the count reaches 10');
        self::assertSame([], self::rows($id));
        self::assertSame([], self::postsFor('MB1'));

        for ($i = 0; $i < 50 && $runner->step($id, 3.0)->more; ++$i) {
            // Stepped on, as the admin or a schedule would.
        }
        $job = $runner->get($id);
        self::assertIsArray($job);
        self::assertSame(['completed', 12], [$job['status'], $job['counters']['created']]);
    }

    /**
     * The plugin's job runner with another clock for its leases and its budgets (the container's own uses
     * `microtime()` and `hrtime()`).
     *
     * @param \Closure(): float $clock
     */
    private static function runnerWithClock(\Closure $clock): JobRunner
    {
        $c = Plugin::getInstance()->container();
        $terms = new TermResolver();
        $writer = new RecordWriter($terms);
        global $wpdb;

        return new JobRunner(
            $c->get(TemplateRepository::class),
            $c->get(JobRepository::class),
            $c->get(RecordRepository::class),
            new RecordPlanner($writer, $terms),
            $writer,
            new TemplateEngine(),
            new ReaderFactory(),
            $c->get(TemplateValidator::class),
            $c->get(FileRepository::class),
            $c->get(SourceRepository::class),
            $c->get(StagedFiles::class),
            new OptionLock($wpdb, null, JobRunner::LOCK_TTL_SECONDS),
            $c->get(Journal::class),
            new Revert($writer, $c->get(Journal::class), $c->get(RecordRepository::class)),
            $clock,
            null,
            // The steps' budgets read the same clock, so each look at it costs the step a second.
            $clock,
        );
    }

    private function makeDue(ScheduleRepository $schedules, string $id): void
    {
        $row = $schedules->find($id);
        self::assertIsArray($row);
        self::assertNotNull($schedules->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]));
    }
}
