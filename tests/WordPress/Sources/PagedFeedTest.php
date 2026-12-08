<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Plugin;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Paging through a URL source's API results on a real WordPress (WordPress Task 28, `template-format.md` §10): the
 * fetch route with a template's source block, the `partial_feed` refusal, and a schedule on a paged source.
 */
final class PagedFeedTest extends TestCase
{
    use JobFixtures;

    private ?LocalHttpServer $feed = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        $this->feed?->stop();
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_the_fetch_route_reads_every_page_the_source_block_pages_through(): void
    {
        $id = $this->pagedSource('PF', 3);

        $one = $this->call('POST', '/sources/' . $id . '/fetch');
        self::assertSame(200, $one->get_status(), (string) wp_json_encode($one->get_data()));
        self::assertSame(1, $one->get_data()['pagesRead']);

        $all = $this->call('POST', '/sources/' . $id . '/fetch', ['source' => self::block()]);
        self::assertSame(200, $all->get_status(), (string) wp_json_encode($all->get_data()));
        self::assertTrue($all->get_data()['changed']);
        // Pages 1 and 2 hold records; page 3 is empty and ends the feed.
        self::assertSame(3, $all->get_data()['pagesRead']);
        $fetch = $this->call('GET', '/sources/' . $id)->get_data()['lastFetch'];
        self::assertSame([3, Paging::key((array) Paging::of(self::block()))], [$fetch['pages'], $fetch['paged']]);
        $staged = (string) file_get_contents((string) \FluxImporter\Sources\StagedFiles::forSite()->path($fetch['stagedId']));
        self::assertSame(
            '{"items":[{"sku":"PF1","name":"Item 1"},{"sku":"PF2","name":"Item 2"},{"sku":"PF3","name":"Item 3"}]}',
            $staged,
        );

        $bad = $this->call('POST', '/sources/' . $id . '/fetch', [
            'source' => ['format' => 'jsonl', 'paging' => ['kind' => 'next', 'path' => 'next']],
        ]);
        self::assertSame([400, 'invalid_source'], [$bad->get_status(), $bad->get_data()['code']]);
        self::assertStringStartsWith('source.paging.kind: ', $bad->get_data()['data']['problems'][0] ?? '');
    }

    public function test_a_missing_entries_phase_on_part_of_a_paged_feed_is_partial_feed(): void
    {
        $id = $this->pagedSource('PP', 3);
        $template = self::pagedTemplate() + ['rules' => ['owner' => 'paged-feed', 'missing' => ['action' => 'trash']]];
        $templateId = $this->saveTemplate('Paged missing', $template);
        $this->call('POST', '/sources/' . $id . '/fetch');

        $refused = $this->call('POST', '/jobs', ['templateId' => $templateId, 'sourceId' => $id, 'dryRun' => true]);
        self::assertSame([409, 'partial_feed'], [$refused->get_status(), $refused->get_data()['code']]);
        self::assertStringContainsString('is its page 1 only', $refused->get_data()['message']);
        // A real job made without a dry run (a schedule's, the CLI's) is refused too.
        try {
            self::runner()->create($templateId, new JobSource(JobSource::SOURCE, $id));
            self::fail('The real job was created');
        } catch (JobException $e) {
            self::assertSame(['partial_feed', 409], [$e->errorCode, $e->status]);
        }
        // Without the phase, page 1 is a feed like any other.
        $skips = $this->call('POST', '/jobs', [
            'templateId' => $templateId,
            'sourceId'   => $id,
            'dryRun'     => true,
            'missing'    => false,
        ]);
        self::assertSame(201, $skips->get_status(), (string) wp_json_encode($skips->get_data()));

        $this->call('POST', '/sources/' . $id . '/fetch', ['source' => self::block()]);
        $dry = $this->call('POST', '/jobs', ['templateId' => $templateId, 'sourceId' => $id, 'dryRun' => true]);
        self::assertSame(201, $dry->get_status(), (string) wp_json_encode($dry->get_data()));
        $ran = $this->drive((int) $dry->get_data()['id']);
        self::assertSame(['completed', 3], [$ran['status'], $ran['read']]);
        // The real run imports the dry run's file: every page.
        $started = $this->call('POST', '/jobs/' . $dry->get_data()['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));
        $real = $this->drive((int) $started->get_data()['id']);
        self::assertSame(['completed', 3], [$real['status'], $real['counters']['created']]);
    }

    public function test_a_schedule_fetches_every_page_and_pauses_on_too_many(): void
    {
        $id = $this->pagedSource('PS', 3);
        $templateId = $this->saveTemplate('Paged schedule', self::pagedTemplate());
        $scheduleId = $this->schedule($templateId, $id);
        $scheduler = Plugin::getInstance()->container()->get(Scheduler::class);
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);

        $this->makeDue($schedules, $scheduleId);
        $scheduler->tick();
        $launch = $schedules->find($scheduleId)['lastLaunch'];
        self::assertSame('started', $launch['outcome'] ?? null, (string) wp_json_encode($launch));
        $job = $this->drive((int) $launch['jobId']);
        self::assertSame(['completed', 3], [$job['status'], $job['counters']['created']]);
        self::assertSame(3, $this->call('GET', '/sources/' . $id)->get_data()['lastFetch']['pages']);

        $one = $this->saveTemplate('One page', self::pagedTemplate(['maxPages' => 1]));
        $oneSchedule = $this->schedule($one, $id);
        $this->makeDue($schedules, $oneSchedule);
        $scheduler->tick();
        $row = $schedules->find($oneSchedule);
        self::assertFalse($row['enabled']);
        self::assertSame('too_many_pages', $row['pause']['reason'] ?? null);
        self::assertSame('TOO_MANY_PAGES', $row['lastLaunch']['errorCode'] ?? null);
        self::assertSame('TOO_MANY_PAGES', $this->call('GET', '/sources/' . $id)->get_data()['lastError']['code']);
    }

    /**
     * A saved URL source over a local feed of `$count` records, two a page (`?page=N`).
     */
    private function pagedSource(string $prefix, int $count): string
    {
        $pages = [];
        foreach (array_chunk(range(1, $count), 2) as $i => $numbers) {
            $pages[$i + 1] = (string) wp_json_encode(['items' => array_map(
                static fn (int $n): array => ['sku' => $prefix . $n, 'name' => 'Item ' . $n],
                $numbers,
            )]);
        }
        $this->feed = LocalHttpServer::pages($pages, '{"items":[]}');
        $source = Plugin::getInstance()->container()->get(SourceRepository::class)->create([
            'name' => 'Paged feed ' . $prefix,
            'url'  => 'http://127.0.0.1:' . $this->feed->port . '/items',
        ]);
        self::assertIsArray($source);

        return (string) $source['id'];
    }

    private function schedule(string $templateId, string $sourceId): string
    {
        $template = $this->call('GET', '/templates/' . $templateId)->get_data();
        $created = $this->call('POST', '/schedules', [
            'name'             => 'Paged ' . $templateId,
            'templateId'       => $templateId,
            'templateRevision' => $template['revision'],
            'sourceId'         => $sourceId,
            'cron'             => '0 6 * * *',
        ]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return (string) $created->get_data()['schedule']['id'];
    }

    private function makeDue(ScheduleRepository $schedules, string $id): void
    {
        $row = $schedules->find($id);
        self::assertIsArray($row);
        self::assertNotNull($schedules->write($id, (int) $row['version'], [
            'nextRunAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60),
        ]));
    }

    /**
     * @param  array<string, mixed> $paging
     * @return array<string, mixed>
     */
    private static function block(array $paging = []): array
    {
        return ['format' => 'json', 'records' => 'items', 'paging' => ['kind' => 'page', 'param' => 'page'] + $paging];
    }

    /**
     * @param  array<string, mixed> $paging
     * @return array<string, mixed>
     */
    private static function pagedTemplate(array $paging = []): array
    {
        return [
            'version' => 1,
            'source'  => self::block($paging),
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ];
    }
}
