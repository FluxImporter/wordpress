<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Jobs\Hooks;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordPlanner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\Revert;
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
 * Run again on the same file and re-import one record (WordPress Task 30; spec "Platform notes", item 8; EmDash Task
 * 34): `reuseStaged` dry runs a saved source's latest staged file without a request to the source, never skipped as
 * unchanged, and `onlyKey` limits a job to the records with one key, with no missing phase and no `minRecords`.
 */
final class RerunTest extends TestCase
{
    use JobFixtures;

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
     * A saved URL source on a local feed serving `$csv`, fetched once when `$fetch`. Returns its id.
     */
    private function source(string $name, string $csv, bool $fetch = true): string
    {
        $this->feed = LocalHttpServer::start($csv, ['Content-Type' => 'text/csv']);
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => $name,
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/feed.csv',
        ]);
        self::assertIsArray($source);
        if ($fetch) {
            $this->fetch((string) $source['id']);
        }

        return (string) $source['id'];
    }

    /**
     * @return array<string, mixed> The fetch's answer.
     */
    private function fetch(string $sourceId): array
    {
        for ($i = 0; $i < 20; ++$i) {
            $fetched = $this->call('POST', '/sources/' . $sourceId . '/fetch');
            self::assertSame(200, $fetched->get_status(), (string) wp_json_encode($fetched->get_data()));
            if (true === $fetched->get_data()['done']) {
                return $fetched->get_data();
            }
        }
        self::fail('The fetch never ended');
    }

    /**
     * `POST jobs` with a source.
     *
     * @param array<string, mixed> $extra
     */
    private function createFromSource(string $templateId, string $sourceId, array $extra = []): \WP_REST_Response
    {
        return $this->call('POST', '/jobs', ['templateId' => $templateId, 'sourceId' => $sourceId] + $extra);
    }

    /**
     * @return array{0: int, 1: ?string, 2: ?string}
     */
    private function refusal(\WP_REST_Response $answer): array
    {
        $data = (array) $answer->get_data();

        return [$answer->get_status(), $data['code'] ?? null, $data['message'] ?? null];
    }

    /**
     * The real run of a completed dry run, run to its end.
     *
     * @param  array<string, mixed> $dry
     * @return array<string, mixed>
     */
    private function startAndDrive(array $dry): array
    {
        self::assertSame('completed', $dry['status'], (string) wp_json_encode($dry));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));

        return $this->drive((int) $started->get_data()['id']);
    }

    public function test_reuse_staged_makes_no_request(): void
    {
        $templateId = $this->saveTemplate('Rerun no request');
        $sourceId = $this->source('Rerun no request feed', self::csv('RN', 1, 2, 3));
        $fetches = $this->feed?->hits();
        self::assertSame(1, $fetches, 'the fetch made one request');
        // The feed changes after the fetch: a request now would read other records.
        $this->feed?->serve(self::csv('RX', 7, 8));

        $created = $this->createFromSource($templateId, $sourceId, ['dryRun' => true, 'reuseStaged' => true]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $dry = $this->drive((int) $created->get_data()['id']);
        self::assertSame(['completed', 3, 3], [$dry['status'], $dry['read'], $dry['counters']['created']]);
        self::assertSame(['RN1', 'RN2', 'RN3'], array_map(static fn ($r): ?string => $r->sourceKey, self::rows((int) $dry['id'])));

        $real = $this->startAndDrive($dry);
        self::assertSame(['completed', 3], [$real['status'], $real['counters']['created']]);
        self::assertSame((int) $dry['id'], $real['dryRunOf'], 'the real run pins its dry run');
        self::postFor('RN2');
        self::assertSame([], self::postsFor('RX7'));
        self::assertSame(1, $this->feed?->hits(), 'neither run made a request to the source');
    }

    public function test_reuse_staged_no_file_is_409(): void
    {
        $templateId = $this->saveTemplate('Rerun no file');
        $never = $this->source('Rerun never fetched', self::csv('RF', 1), false);
        $noFile = [409, 'no_staged_file', 'The source "Rerun never fetched" has no staged file to run again; fetch it first'];
        self::assertSame($noFile, $this->refusal(
            $this->createFromSource($templateId, $never, ['dryRun' => true, 'reuseStaged' => true]),
        ));
        self::assertSame(0, $this->feed?->hits(), 'the refusal fetches nothing either');

        // Fetched, then its file deleted (a cleanup): the same refusal.
        $this->feed?->stop();
        $sourceId = $this->source('Rerun file gone', self::csv('RF', 1, 2));
        $created = $this->createFromSource($templateId, $sourceId, ['dryRun' => true, 'reuseStaged' => true]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $dry = $this->drive((int) $created->get_data()['id']);
        $stagedId = (string) $this->call('GET', '/sources/' . $sourceId)->get_data()['lastFetch']['stagedId'];
        StagedFiles::forSite()->delete($stagedId);
        self::assertSame(
            [409, 'no_staged_file', 'The source "Rerun file gone" has no staged file to run again; fetch it first'],
            $this->refusal($this->createFromSource($templateId, $sourceId, ['dryRun' => true, 'reuseStaged' => true])),
        );
        // The dry run's file is gone too: its real run is refused before a job exists.
        $start = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(
            [409, 'no_staged_file', sprintf('The file dry run %d read is no longer stored; run the dry run again', $dry['id'])],
            $this->refusal($start),
        );
        self::assertNull(self::jobRows()->find((int) $dry['id'])['startedAs'], 'the dry run is not claimed');

        // reuseStaged makes a dry run of a saved source's file, without a fetch to force.
        $fileId = $this->upload(self::csv('RF', 1));
        foreach (
            [
                [['fileId' => $fileId, 'dryRun' => true, 'reuseStaged' => true], 'reuseStaged needs sourceId'],
                [['sourceId' => $sourceId, 'dryRun' => true, 'reuseStaged' => true, 'force' => true], 'reuseStaged takes no force: it makes no fetch'],
                [['sourceId' => $sourceId, 'dryRun' => false, 'reuseStaged' => true], 'reuseStaged makes a dry run; import it with jobs/{id}/start'],
                [['sourceId' => $sourceId, 'reuseStaged' => true], 'reuseStaged makes a dry run; import it with jobs/{id}/start'],
            ] as [$body, $message]
        ) {
            self::assertSame(
                [400, 'invalid_options', $message],
                $this->refusal($this->call('POST', '/jobs', ['templateId' => $templateId] + $body)),
                (string) wp_json_encode($body),
            );
        }
    }

    public function test_rerun_never_skipped_as_unchanged(): void
    {
        $templateId = $this->saveTemplate('Rerun unchanged');
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $sourceId = $this->source('Rerun unchanged feed', self::csv('RU', 1, 2, 3), false);
        $created = $this->call('POST', '/schedules', [
            'name'             => 'Rerun unchanged',
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $sourceId,
            'cron'             => '0 6 * * *',
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['schedule']['id'];
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $scheduler = Plugin::getInstance()->container()->get(Scheduler::class);
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        $first = $schedules->find($id)['lastLaunch'];
        self::assertSame('started', $first['outcome'] ?? null);
        self::assertSame('completed', self::runner()->get((int) $first['jobId'])['status'] ?? null);
        // The same feed again: the schedule skips it.
        $this->makeDue($schedules, $id);
        $scheduler->tick();
        self::assertSame('unchanged', $schedules->find($id)['lastLaunch']['outcome'] ?? null);
        $hits = $this->feed?->hits();

        // Run again on the same file: the same content and template, asked for on purpose, runs.
        $again = $this->createFromSource($templateId, $sourceId, ['dryRun' => true, 'reuseStaged' => true]);
        self::assertSame(201, $again->get_status(), (string) wp_json_encode($again->get_data()));
        $dry = $this->drive((int) $again->get_data()['id']);
        self::assertSame(['completed', 3], [$dry['status'], $dry['counters']['unchanged']]);
        $real = $this->startAndDrive($dry);
        self::assertSame(['completed', 3, 0], [$real['status'], $real['counters']['unchanged'], $real['counters']['created']]);
        self::assertSame($hits, $this->feed?->hits(), 'no request to the source');
        $lastImport = $schedules->find($id)['lastImport'];
        self::assertSame((int) $first['jobId'], (int) ($lastImport['jobId'] ?? 0), 'the schedule\'s last import stays its own');
    }

    public function test_jobs_list_says_which_imports_can_run_again(): void
    {
        $templateId = $this->saveTemplate('Rerun staged flag');
        $sourceId = $this->source('Rerun staged flag feed', self::csv('RS', 1, 2));
        $created = $this->createFromSource($templateId, $sourceId, ['dryRun' => true]);
        $fromSource = $this->startAndDrive($this->drive((int) $created->get_data()['id']));
        $fromUpload = $this->import($templateId, $this->upload(self::csv('RS', 1, 2)));
        $staged = function (): array {
            $out = [];
            foreach ($this->call('GET', '/jobs')->get_data()['items'] as $item) {
                $out[$item['id']] = $item['staged'] ?? null;
            }
            return $out;
        };
        $list = $staged();
        self::assertTrue($list[$fromSource['id']], 'its file is still the source\'s latest fetch');
        self::assertFalse($list[$fromUpload['id']], 'an upload has no source to read again');
        $dryRuns = $this->call('GET', '/jobs?dryRun=1')->get_data()['items'];
        self::assertArrayNotHasKey('staged', $dryRuns[0], 'only imports say it');

        // A new fetch of other content: the import's file is no longer the latest.
        $this->feed?->serve(self::csv('RS', 1, 2, 3));
        $this->fetch($sourceId);
        self::assertFalse($staged()[$fromSource['id']]);
    }

    public function test_only_key_plans_one_record(): void
    {
        $templateId = $this->saveTemplate('Only key');
        $fileId = $this->upload(self::csv('OK', 1, 2, 3));
        $created = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId'     => $fileId,
            'dryRun'     => true,
            'onlyKey'    => ' OK2 ',
            'minRecords' => 50,
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        self::assertSame(['OK2', null], [$created->get_data()['onlyKey'], $created->get_data()['minRecords']]);
        $dry = $this->drive((int) $created->get_data()['id']);
        self::assertSame(['completed', 3, 1], [$dry['status'], $dry['read'], $dry['counters']['created']]);
        $rows = self::rows((int) $dry['id']);
        self::assertSame(['OK2'], array_map(static fn ($r): ?string => $r->sourceKey, $rows), 'one row: the key\'s');

        $real = $this->startAndDrive($dry);
        self::assertSame(['completed', 'OK2', 1], [$real['status'], $real['onlyKey'], $real['counters']['created']]);
        self::postFor('OK2');
        self::assertSame([], self::postsFor('OK1'));
        self::assertSame([], self::postsFor('OK3'));

        // A key is 1 to 256 characters, as keys are read (trimmed), so any key the importer accepts can be re-imported.
        $max = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'fileId'     => $fileId,
            'dryRun'     => true,
            'onlyKey'    => str_repeat('é', 256),
        ]);
        self::assertSame(201, $max->get_status(), (string) wp_json_encode($max->get_data()));
        foreach (['', '   ', str_repeat('k', 257), 7, ['OK2'], true] as $invalid) {
            self::assertSame(
                [400, 'invalid_options', 'onlyKey must be 1-256 characters'],
                $this->refusal($this->call('POST', '/jobs', [
                    'templateId' => $templateId,
                    'fileId'     => $fileId,
                    'dryRun'     => true,
                    'onlyKey'    => $invalid,
                ])),
                var_export($invalid, true),
            );
        }
    }

    public function test_only_key_turns_missing_phase_off(): void
    {
        $template = ['rules' => ['owner' => 'shop-only', 'missing' => ['action' => 'trash', 'maxPercent' => 100]]]
            + self::postsTemplate();
        $templateId = $this->saveTemplate('Only key missing', $template);
        $this->import($templateId, $this->upload(self::csv('OM', 1, 2, 3)));
        $owned = array_map(static fn (int $n): int => self::postFor('OM' . $n)->ID, [1, 2, 3]);

        // The file has one record more, and the job asks for the phase: one key is never the whole feed.
        $dry = $this->dryRun($templateId, $this->upload(self::csv('OM', 2, 4)), [
            'onlyKey' => 'OM2',
            'missing' => ['maxPercent' => 100],
        ]);
        self::assertSame(['completed', null, 1], [$dry['status'], $dry['missing'], $dry['counters']['unchanged']]);
        $real = $this->startAndDrive($dry);
        self::assertSame(['completed', null, 0], [$real['status'], $real['missing'], $real['counters']['removed']]);
        foreach ($owned as $id) {
            self::assertSame('publish', get_post_status($id), 'nothing is removed');
        }
        self::assertSame([], $this->removed);
        self::assertSame([], self::postsFor('OM4'));
    }

    public function test_only_key_without_match_is_key_not_found(): void
    {
        $template = self::postsTemplate();
        $template['source'] = ['format' => 'csv', 'filter' => '$number(price) > 1'];
        $templateId = $this->saveTemplate('Only key not found', $template);
        $fileId = $this->upload(self::csv('KN', 1, 2, 3));

        $dry = $this->dryRun($templateId, $fileId, ['onlyKey' => 'KN9']);
        self::assertSame('failed', $dry['status']);
        self::assertSame(['code' => 'KEY_NOT_FOUND', 'message' => 'No record in the file has the key "KN9"'], $dry['error']);
        self::assertSame([], self::rows((int) $dry['id']), 'nothing is planned');
        $start = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame([409, 'dry_run_incomplete'], array_slice($this->refusal($start), 0, 2));

        // A record with the key that the filter drops is found: it is filtered, not missing.
        $filtered = $this->dryRun($templateId, $fileId, ['onlyKey' => 'KN1']);
        self::assertSame(['completed', 1], [$filtered['status'], $filtered['counters']['filtered']]);
    }

    public function test_only_key_reads_past_records_across_steps(): void
    {
        $templateId = $this->saveTemplate('Only key steps');
        // Each look at the clock costs a second: a three-second step reads a few records only.
        $now = (float) time();
        $runner = self::runnerWithClock(static function () use (&$now): float {
            $now += 1.0;
            return $now;
        });
        $id = $runner->create(
            $templateId,
            new JobSource(JobSource::FILE, $this->tempFile(self::csv('OS', ...range(1, 12)))),
            ['origin' => 'cli', 'onlyKey' => 'OS11'],
        );

        $first = $runner->step($id, 3.0);
        self::assertTrue($first->more, 'the step ended before the key');
        $read = (int) self::jobRows()->find($id)['cursor']['seq'];
        self::assertGreaterThan(0, $read, 'the records read past keep their place');
        self::assertSame([], self::rows($id));

        for ($i = 0; $i < 50 && $runner->step($id, 3.0)->more; ++$i) {
            // Stepped on, as the admin or a schedule would.
        }
        $job = $runner->get($id);
        self::assertIsArray($job);
        self::assertSame(['completed', 12, 1], [$job['status'], $job['read'], $job['counters']['created']]);
        self::assertSame(['OS11'], array_map(static fn ($r): ?string => $r->sourceKey, self::rows($id)));
        self::postFor('OS11');
        self::assertSame([], self::postsFor('OS12'));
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
