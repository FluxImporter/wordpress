<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Url;

use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Template\Problem;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Paging through API results for URL sources (WordPress Task 28, `template-format.md` §10): the kinds, the stop rules
 * and `maxPages`, the merge, the origin rule, the limits, change detection, and fetch steps that resume at a page.
 */
final class PagingTest extends TestCase
{
    private const API = 'https://api.example.com/items';

    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_link_header_next_followed(): void
    {
        $this->json(self::API, ['items' => [['id' => 1], ['id' => 2]]], ['Link' => '</items?p=2>; rel="next"']);
        $this->json(self::API . '?p=2', ['items' => [['id' => 3]]], ['Link' => '<items?p=3>; rel="next"']);
        $this->json(self::API . '?p=3', ['items' => [['id' => 4]]]);
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'link'], 'items');

        $outcome = $this->h->runner->run($id, false, null, $paged);

        self::assertTrue($outcome->changed);
        self::assertSame(
            '{"items":[{"id":1},{"id":2},{"id":3},{"id":4}]}',
            $this->h->stagedContent((string) $outcome->fetch?->stagedId),
        );
        self::assertSame([self::API, self::API . '?p=2', self::API . '?p=3'], $this->urls());
        self::assertSame(3, $outcome->fetch?->pages);
        self::assertSame(Paging::key($paged), $outcome->fetch?->paged);
        self::assertSame(3, $outcome->toArray()['pagesRead']);
        self::assertSame([], $this->h->partFiles());
    }

    public function test_next_url_from_body_path(): void
    {
        $this->json(self::API, ['data' => [1], 'meta' => ['next' => '?cursor=b']]);
        $this->json(self::API . '?cursor=b', ['data' => [2], 'meta' => ['next' => '/items?cursor=c']]);
        $this->json(self::API . '?cursor=c', ['data' => [3], 'meta' => ['next' => null]]);
        $id = $this->h->source(self::API);

        $outcome = $this->h->runner->run($id, false, null, self::paged(['kind' => 'next', 'path' => 'meta.next'], 'data'));

        self::assertSame(
            '{"data":[1,2,3],"meta":{"next":"?cursor=b"}}',
            $this->h->stagedContent((string) $outcome->fetch?->stagedId),
        );
        self::assertSame(3, $outcome->fetch?->pages);
    }

    public function test_page_and_offset_stop_on_empty_page(): void
    {
        $this->json(self::API . '?page=1', ['results' => [1, 2]]);
        $this->json(self::API . '?page=2', ['results' => [3]]);
        $this->json(self::API . '?page=3', ['results' => []]);
        $byPage = $this->h->source(self::API, null, 'By page');
        $outcome = $this->h->runner->run($byPage, false, null, self::paged(['kind' => 'page', 'param' => 'page'], 'results'));
        self::assertSame('{"results":[1,2,3]}', $this->h->stagedContent((string) $outcome->fetch?->stagedId));
        self::assertSame(3, $outcome->fetch?->pages);

        // The offset moves by the records each page returned, not by size (the API's own maximum is lower).
        $this->h->server->requests = [];
        $products = 'https://api.example.com/products';
        $this->h->server->on($products . '?skip=0&limit=5', self::jsonl("{\"id\":1}\n{\"id\":2}\n"));
        $this->h->server->on($products . '?skip=2&limit=5', self::jsonl("{\"id\":3}\n"));
        $this->h->server->on($products . '?skip=3&limit=5', self::jsonl("\n"));
        $byOffset = $this->h->source($products, null, 'By offset');
        $outcome = $this->h->runner->run($byOffset, false, null, Paging::of([
            'format' => 'jsonl',
            'paging' => ['kind' => 'offset', 'param' => 'skip', 'size' => 5, 'sizeParam' => 'limit'],
        ]));
        self::assertSame("{\"id\":1}\n{\"id\":2}\n{\"id\":3}\n", $this->h->stagedContent((string) $outcome->fetch?->stagedId));
        self::assertSame(
            [$products . '?skip=0&limit=5', $products . '?skip=2&limit=5', $products . '?skip=3&limit=5'],
            $this->urls(),
        );
    }

    public function test_too_many_pages_fails(): void
    {
        $this->json(self::API . '?page=1', ['items' => ['old']]);
        $this->json(self::API . '?page=2', ['items' => []]);
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'page', 'param' => 'page', 'maxPages' => 2], 'items');
        $good = $this->h->runner->run($id, false, null, $paged);
        for ($n = 1; $n <= 3; $n++) {
            $this->json(self::API . '?page=' . $n, ['items' => ['p' . $n]]);
        }

        $error = $this->failure($id, $paged);

        self::assertSame('TOO_MANY_PAGES', $error->errorCode);
        self::assertSame(413, $error->httpStatus);
        $row = $this->h->row($id);
        self::assertSame('TOO_MANY_PAGES', $row['lastError']['code'] ?? null);
        self::assertSame($good->fetch?->stagedId, $row['lastFetch']?->stagedId, 'the last good fetch stays');
        self::assertSame('{"items":["old"]}', $this->h->stagedContent((string) $good->fetch?->stagedId));
        self::assertCount(1, $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_other_origin_next_refused_and_no_credential_sent(): void
    {
        $this->h->credentials->set('api-key', 'k3y-value', 'header', 'X-Api-Key');
        $this->json(self::API, ['items' => [1]], ['Link' => '<https://evil.example.net/items?p=2>; rel="next"']);
        $this->json('https://evil.example.net/items?p=2', ['items' => [2]]);
        $id = $this->h->source(self::API, 'api-key');

        $error = $this->failure($id, self::paged(['kind' => 'link'], 'items'));

        self::assertSame('PAGING_OTHER_HOST', $error->errorCode);
        self::assertSame(400, $error->httpStatus);
        self::assertStringContainsString('https://evil.example.net', $error->getMessage());
        self::assertSame([self::API], $this->urls(), 'the other host is never asked');
        self::assertSame('k3y-value', $this->h->server->requests[0]['headers']['x-api-key'] ?? null);
        self::assertSame([], $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_every_page_counts_toward_upload_limit(): void
    {
        $this->h->maxBytes = 100;
        for ($n = 1; $n <= 3; $n++) {
            $this->json(self::API . '?page=' . $n, ['items' => [str_repeat((string) $n, 30)]]);
        }
        $id = $this->h->source(self::API);

        $error = $this->failure($id, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));

        self::assertSame('TOO_LARGE', $error->errorCode);
        self::assertSame(413, $error->httpStatus);
        self::assertStringContainsString('100 bytes', $error->getMessage());
        self::assertCount(3, $this->h->server->requests);
        self::assertSame([], $this->h->partFiles());
    }

    public function test_unchanged_by_merged_hash(): void
    {
        $this->json(self::API . '?page=1', ['items' => [1]], ['ETag' => '"v1"', 'Last-Modified' => 'Tue, 01 Dec 2026 12:00:00 GMT']);
        $this->json(self::API . '?page=2', ['items' => [2]]);
        $this->json(self::API . '?page=3', ['items' => []]);
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'page', 'param' => 'page'], 'items');
        $first = $this->h->runner->run($id, false, null, $paged);
        $this->h->server->requests = [];

        $second = $this->h->runner->run($id, false, null, $paged);

        self::assertFalse($second->changed);
        self::assertSame($first->fetch?->stagedId, $second->fetch?->stagedId);
        self::assertSame($first->fetch?->sha256, $second->fetch?->sha256);
        self::assertSame(3, $second->fetch?->pages);
        self::assertCount(1, $this->h->stagedFiles());
        foreach ($this->h->server->requests as $request) {
            self::assertArrayNotHasKey('if-none-match', $request['headers'], 'a page never sends a validator');
            self::assertArrayNotHasKey('if-modified-since', $request['headers']);
        }

        // A page that changes changes the merged file.
        $this->json(self::API . '?page=2', ['items' => [2, 'new']]);
        $third = $this->h->runner->run($id, false, null, $paged);
        self::assertTrue($third->changed);
        self::assertSame('{"items":[1,2,"new"]}', $this->h->stagedContent((string) $third->fetch?->stagedId));
    }

    public function test_resumes_at_page_boundary_after_step_cut(): void
    {
        // Each page takes 8 s to arrive, so a 20 s step reads two and is cut in the third.
        for ($n = 1; $n <= 4; $n++) {
            $this->h->server->on(self::API . '?page=' . $n, new FakeResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['items' => 4 === $n ? [] : [str_repeat((string) $n, 56)]]),
                8.0,
            ));
        }
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'page', 'param' => 'page'], 'items');

        $first = $this->h->runner->step($id, false, null, $paged);

        self::assertFalse($first->done);
        $cursor = $this->h->row($id)['fetchState']['cursor'] ?? null;
        self::assertIsArray($cursor);
        self::assertSame(2, $cursor['index']);
        self::assertSame(self::API . '?page=3', $cursor['next']);
        self::assertSame([self::API . '?page=1', self::API . '?page=2', self::API . '?page=3'], $this->urls());

        $this->h->server->requests = [];
        $done = $this->h->runner->step($id, false, null, $paged);
        while (! $done->done) {
            $done = $this->h->runner->step($id, false, null, $paged);
        }

        self::assertTrue($done->changed);
        self::assertSame(self::API . '?page=3', $this->urls()[0], 'the cut page is asked for again, from its start');
        self::assertSame(
            sprintf('{"items":["%s","%s","%s"]}', str_repeat('1', 56), str_repeat('2', 56), str_repeat('3', 56)),
            $this->h->stagedContent((string) $done->fetch?->stagedId),
        );
        self::assertSame(4, $done->fetch?->pages);
    }

    public function test_a_killed_step_redoes_its_pages_from_the_saved_cursor(): void
    {
        for ($n = 1; $n <= 4; $n++) {
            $this->h->server->on(self::API . '?page=' . $n, new FakeResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['items' => 4 === $n ? [] : ['r' . $n]]),
                null,
                12.0,
            ));
        }
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'page', 'param' => 'page'], 'items');
        $first = $this->h->runner->step($id, false, null, $paged);
        self::assertFalse($first->done);

        // The next step is killed by max_execution_time after writing a page the cursor never saw.
        $row = $this->h->row($id);
        $state = $row['fetchState'];
        $part = $this->h->staged->partPath((string) $state['part']);
        file_put_contents($part, ',"lost"', FILE_APPEND);
        $this->h->sources->update($id, (int) $row['revision'], ['fetchState' => array_merge($state, [
            'step'          => (int) $state['step'] + 1,
            'stepStartedAt' => $this->h->clock->now,
            'lockUntil'     => $this->h->clock->now + 50.0,
        ])]);
        $this->h->clock->advance(55.0);

        do {
            $outcome = $this->h->runner->step($id, false, null, $paged);
        } while (! $outcome->done);

        self::assertSame('{"items":["r1","r2","r3"]}', $this->h->stagedContent((string) $outcome->fetch?->stagedId));
    }

    public function test_a_web_step_yields_between_pages(): void
    {
        $this->h->stepSeconds = 120.0;
        for ($n = 1; $n <= 5; $n++) {
            $this->h->server->on(self::API . '?page=' . $n, new FakeResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['items' => 5 === $n ? [] : [$n]]),
                null,
                10.0,
            ));
        }
        $id = $this->h->source(self::API);
        $paged = self::paged(['kind' => 'page', 'param' => 'page'], 'items');
        $start = $this->h->clock->now;

        $first = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, $paged);

        self::assertFalse($first->done);
        self::assertEqualsWithDelta($start + 30.0, $this->h->clock->now, 0.5, 'it stops after the page that passes 25 s');
        self::assertCount(3, $this->h->server->requests);
        $done = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, $paged);
        self::assertTrue($done->done);
        self::assertSame('{"items":[1,2,3,4]}', $this->h->stagedContent((string) $done->fetch?->stagedId));
    }

    public function test_a_page_that_cannot_finish_within_one_step_is_timeout_naming_wp_cli(): void
    {
        $this->h->server->on(self::API . '?page=1', new FakeResponse(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode(['items' => [str_repeat('x', 1000)]]),
            20.0,
        ));
        $id = $this->h->source(self::API);

        $error = $this->failure($id, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));

        self::assertSame('TIMEOUT', $error->errorCode);
        self::assertStringContainsString('Page 1', $error->getMessage());
        self::assertStringContainsString('wp flux-importer fetch', $error->getMessage());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_a_fetch_under_way_with_other_paging_starts_again(): void
    {
        $this->h->stepSeconds = 120.0;
        for ($n = 1; $n <= 4; $n++) {
            $this->h->server->on(self::API . '?page=' . $n, new FakeResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['items' => 4 === $n ? [] : [$n]]),
                null,
                13.0,
            ));
        }
        $this->h->server->on(self::API, new FakeResponse(200, ['Content-Type' => 'application/json'], '{"items":[0]}'));
        $id = $this->h->source(self::API);
        $byPage = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, self::paged(
            ['kind' => 'page', 'param' => 'page'],
            'items',
        ));
        self::assertFalse($byPage->done);

        $other = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, self::paged(['kind' => 'link'], 'items'));

        self::assertTrue($other->done);
        self::assertSame('{"items":[0]}', $this->h->stagedContent((string) $other->fetch?->stagedId));
        self::assertSame(Paging::key(self::paged(['kind' => 'link'], 'items')), $other->fetch?->paged);
        self::assertSame([], $this->h->partFiles(), 'the other fetch\'s part file is gone');
    }

    public function test_a_fetch_that_loses_the_lease_deletes_nothing(): void
    {
        // Review I1: request B, with other paging, reads the row while request A's paged fetch is between steps; A
        // takes the lease first. B must not delete A's part file before its own lease fails.
        $this->h->stepSeconds = 120.0;
        $this->slowPages();
        $id = $this->h->source(self::API);
        $byPage = self::paged(['kind' => 'page', 'param' => 'page'], 'items');
        self::assertFalse($this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, $byPage)->done);
        self::assertCount(1, $this->h->partFiles());
        $before = $this->partContents();
        self::assertNotSame([''], $before);

        $GLOBALS['wpdb']->onUpdate = function () use ($id): void {
            $GLOBALS['wpdb']->onUpdate = null;
            // Request A leases the row between B's read and B's compare-and-set.
            $row = $this->h->row($id);
            $this->h->sources->update($id, (int) $row['revision'], ['fetchState' => array_merge(
                (array) $row['fetchState'],
                ['stepStartedAt' => $this->h->clock->now, 'lockUntil' => $this->h->clock->now + 50.0],
            )]);
        };
        try {
            $this->h->runner->step($id, false, null, self::paged(['kind' => 'link'], 'items'));
            self::fail('Request B took a lease request A holds');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_IN_PROGRESS', $e->errorCode);
        } finally {
            $GLOBALS['wpdb']->onUpdate = null;
        }

        self::assertSame($before, $this->partContents(), 'request A\'s part file is untouched');
    }

    public function test_the_same_paging_written_another_way_keeps_the_fetch(): void
    {
        // Review M1: the wizard's block and the saved template differ in key order or maxPages only.
        $this->h->stepSeconds = 120.0;
        $this->slowPages();
        $id = $this->h->source(self::API);
        $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS, self::paged(
            ['kind' => 'page', 'param' => 'page'],
            'items',
        ));
        $this->h->server->requests = [];

        $done = $this->h->runner->run($id, false, null, self::paged(
            ['param' => 'page', 'maxPages' => 50, 'kind' => 'page'],
            'items',
        ));

        self::assertSame(self::API . '?page=3', $this->urls()[0], 'the fetch went on from its cursor');
        self::assertSame('{"items":[1,2,3]}', $this->h->stagedContent((string) $done->fetch?->stagedId));
    }

    public function test_a_page_over_the_per_page_cap_is_too_large(): void
    {
        // Review I2: every page is held and decoded in memory, so one page is capped (EmDash's 8 MiB on Workers).
        $this->h->maxBytes = 50_000_000;
        $cap = UrlProvider::pageCap();
        self::assertLessThanOrEqual(UrlProvider::PAGE_MAX_BYTES, $cap);
        $this->json(self::API . '?page=1', ['items' => [1]]);
        $this->h->server->on(self::API . '?page=2', new FakeResponse(
            200,
            ['Content-Type' => 'application/json'],
            '{"items":["' . str_repeat('x', $cap) . '"]}',
        ));
        $id = $this->h->source(self::API);

        $error = $this->failure($id, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));

        self::assertSame('TOO_LARGE', $error->errorCode);
        self::assertSame(413, $error->httpStatus);
        self::assertSame(
            sprintf('Page 2 is larger than %d bytes, the most one page may be on this site', $cap),
            $error->getMessage(),
        );
        self::assertSame([], $this->h->partFiles());
    }

    public function test_one_page_too_many_reads_in_the_singular(): void
    {
        // Review M3.
        $this->json(self::API . '?page=1', ['items' => [1]]);
        $this->json(self::API . '?page=2', ['items' => [2]]);
        $id = $this->h->source(self::API);

        $error = $this->failure($id, self::paged(['kind' => 'page', 'param' => 'page', 'maxPages' => 1], 'items'));

        self::assertSame(
            'The feed has more than 1 page with records, the most source.paging.maxPages allows',
            $error->getMessage(),
        );
    }

    public function test_start_beyond_the_safe_integers_is_a_problem(): void
    {
        // Review M7: JavaScript's safe integers, as on EmDash.
        self::assertSame(
            [],
            Paging::problems(['kind' => 'page', 'param' => 'p', 'start' => 9007199254740991], 'json'),
        );
        self::assertSame(
            ['source.paging.start'],
            array_column(Paging::problems(['kind' => 'page', 'param' => 'p', 'start' => 9007199254740992], 'json'), 0),
        );
    }

    public function test_the_timeout_names_the_source_to_fetch(): void
    {
        // Review M4: the command names the source, not a placeholder.
        $this->h->server->on(self::API . '?page=1', new FakeResponse(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode(['items' => [str_repeat('x', 1000)]]),
            20.0,
        ));
        $id = $this->h->source(self::API);

        $error = $this->failure($id, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));

        self::assertSame('TIMEOUT', $error->errorCode);
        self::assertStringContainsString('wp flux-importer fetch ' . $id . ' --template=', $error->getMessage());
        self::assertStringNotContainsString('<source>', $error->getMessage());
    }

    /**
     * Pages 1-3 of one record each and an empty page 4, each 13 s to arrive.
     */
    private function slowPages(): void
    {
        for ($n = 1; $n <= 4; $n++) {
            $this->h->server->on(self::API . '?page=' . $n, new FakeResponse(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode(['items' => 4 === $n ? [] : [$n]]),
                null,
                13.0,
            ));
        }
    }

    /**
     * @return list<string> The part files' contents.
     */
    private function partContents(): array
    {
        $out = [];
        foreach ($this->h->partFiles() as $name) {
            $out[] = (string) file_get_contents($this->h->dir . '/flux-importer/parts/' . $name);
        }
        return $out;
    }

    public function test_an_unpaged_fetch_reads_page_1_and_says_so(): void
    {
        $this->json(self::API, ['items' => [1]], ['Link' => '</items?p=2>; rel="next"']);
        $this->json(self::API . '?p=2', ['items' => [2]]);
        $id = $this->h->source(self::API);
        $paged = $this->h->runner->run($id, false, null, self::paged(['kind' => 'link'], 'items'));
        self::assertSame(2, $paged->fetch?->pages);

        $single = $this->h->runner->run($id, true);

        self::assertSame(1, $single->fetch?->pages);
        self::assertNull($single->fetch?->paged);
        self::assertSame('{"items":[1]}', $this->h->stagedContent((string) $single->fetch?->stagedId));
    }

    public function test_paging_refused_for_csv(): void
    {
        $problems = (new TemplateValidator(null, []))->validate([
            'version' => 1,
            'source'  => ['format' => 'csv', 'paging' => ['kind' => 'link']],
            'key'     => ['from' => 'id'],
            'fields'  => ['post_title' => ['type' => 'text', 'from' => 'name']],
        ]);

        self::assertSame(['source.paging'], array_map(static fn (Problem $p): string => $p->path, $problems));
        self::assertStringContainsString('json and jsonl', $problems[0]->message);
    }

    public function test_paging_has_no_effect_without_a_url_source(): void
    {
        self::assertNull(Paging::of(['format' => 'json', 'records' => 'items']));
        self::assertNull(Paging::of(['format' => 'csv', 'paging' => ['kind' => 'link']]));
        self::assertSame(
            ['format' => 'jsonl', 'records' => null, 'paging' => ['kind' => 'link']],
            Paging::of(['format' => 'jsonl', 'paging' => (object) ['kind' => 'link']]),
        );
    }

    public function test_built_urls_keep_the_fragment_and_the_other_parameters(): void
    {
        $url = 'https://api.example.com/items?sort=name&q=a+b&page=7&tag=x%2Fy&page=8#top';

        self::assertSame(
            'https://api.example.com/items?sort=name&q=a+b&page=1&tag=x%2Fy#top',
            Paging::firstUrl(['kind' => 'page', 'param' => 'page'], $url),
        );
        self::assertSame(
            'https://api.example.com/items?a=1&page+no=0&limit=10',
            Paging::firstUrl(
                ['kind' => 'offset', 'param' => 'page no', 'size' => 10, 'sizeParam' => 'limit'],
                'https://api.example.com/items?a=1',
            ),
        );
        self::assertSame('https://api.example.com/items#top', Paging::firstUrl(['kind' => 'link'], 'https://api.example.com/items#top'));
    }

    public function test_the_key_leaves_out_max_pages_and_fills_in_start(): void
    {
        $a = self::paged(['kind' => 'page', 'param' => 'p', 'maxPages' => 5], 'items');
        $b = self::paged(['kind' => 'page', 'param' => 'p', 'start' => 1], 'items');
        $c = self::paged(['kind' => 'page', 'param' => 'p', 'start' => 0], 'items');

        self::assertSame(Paging::key($a), Paging::key($b));
        self::assertNotSame(Paging::key($a), Paging::key($c));
        self::assertNotSame(Paging::key($a), Paging::key(self::paged(['kind' => 'page', 'param' => 'p'], 'data')));
    }

    public function test_oauth_bearer_on_every_page_and_invalidates_once_after_401(): void
    {
        $h = $this->oauthHarness();
        try {
            $page2 = 0;
            $h->server->on(self::API . '?page=1', self::page(['items' => [1]]));
            $h->server->on(self::API . '?page=2', static function () use (&$page2): FakeResponse {
                return 1 === ++$page2 ? new FakeResponse(401) : self::page(['items' => [2]]);
            });
            $h->server->on(self::API . '?page=3', self::page(['items' => [3]]));
            $h->server->on(self::API . '?page=4', self::page(['items' => []]));
            $id = $h->source(self::API, 'api');

            $outcome = $h->runner->run($id, false, null, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));

            self::assertSame('{"items":[1,2,3]}', $h->stagedContent((string) $outcome->fetch?->stagedId));
            self::assertSame(
                [
                    [self::API . '?page=1', 'Bearer t1'],
                    [self::API . '?page=2', 'Bearer t1'],
                    [self::API . '?page=2', 'Bearer t2'],
                    [self::API . '?page=3', 'Bearer t2'],
                    [self::API . '?page=4', 'Bearer t2'],
                ],
                array_map(static fn (array $r): array => [$r['url'], $r['headers']['authorization'] ?? null], $h->server->requests),
            );
            self::assertSame(1, $h->oauth?->protocol->calls['refresh']);
        } finally {
            $h->cleanup();
        }
    }

    public function test_oauth_repeated_401_on_a_page_is_auth_failed(): void
    {
        $h = $this->oauthHarness();
        try {
            $h->server->on(self::API . '?page=1', self::page(['items' => [1]]));
            $h->server->on(self::API . '?page=2', new FakeResponse(401));
            $id = $h->source(self::API, 'api');

            try {
                $h->runner->run($id, false, null, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));
                self::fail('A second 401 was accepted');
            } catch (ProviderError $e) {
                self::assertSame('AUTH_FAILED', $e->errorCode);
                self::assertStringNotContainsString('t1', $e->getMessage());
                self::assertStringNotContainsString('t2', $e->getMessage());
            }
            self::assertSame(
                ['Bearer t1', 'Bearer t1', 'Bearer t2'],
                array_map(static fn (array $r): ?string => $r['headers']['authorization'] ?? null, $h->server->requests),
            );
            self::assertSame(1, $h->oauth?->protocol->calls['refresh']);
            self::assertSame([], $h->stagedFiles());
        } finally {
            $h->cleanup();
        }
    }

    public function test_oauth_refresh_does_not_start_with_too_little_of_the_fetch_left(): void
    {
        // One step for the whole fetch, so no page is cut at a step's end and asked for again.
        $h = $this->oauthHarness(120.0);
        try {
            $clock = $h->clock;
            // Seven pages take 84 s of the fetch's 120 s, leaving 36 s: less than a token request and the write margin.
            for ($n = 1; $n <= 7; $n++) {
                $h->server->on(self::API . '?page=' . $n, static function () use ($clock, $n): FakeResponse {
                    $clock->advance(12.0);
                    return self::page(['items' => [$n]]);
                });
            }
            $h->server->on(self::API . '?page=8', new FakeResponse(401));
            $id = $h->source(self::API, 'api');

            try {
                $h->runner->run($id, false, null, self::paged(['kind' => 'page', 'param' => 'page'], 'items'));
                self::fail('The fetch should have failed');
            } catch (ProviderError $e) {
                self::assertSame('CONNECT_FAILED', $e->errorCode, $e->getMessage());
                self::assertStringContainsString('fetch again', $e->getMessage());
            }
            self::assertSame(0, $h->oauth?->protocol->calls['refresh'], 'no refresh was sent');
            self::assertSame('r1', $h->oauth?->tokens->read('api')['refreshToken'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    public function test_a_step_that_waits_on_a_refresh_keeps_the_part_file_check(): void
    {
        $h = $this->oauthHarness();
        try {
            // Fresh for step 1 (75 s from expiry), due a refresh by step 2 (55 s).
            $h->oauth?->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $h->clock->now + 75]);
            $clock = $h->clock;
            foreach ([1 => [1], 2 => [2], 3 => [3], 4 => []] as $n => $items) {
                $h->server->on(self::API . '?page=' . $n, static function () use ($clock, $items): FakeResponse {
                    $clock->advance(10.0);
                    return self::page(['items' => $items]);
                });
            }
            $id = $h->source(self::API, 'api');
            $paged = self::paged(['kind' => 'page', 'param' => 'page'], 'items');

            $first = $h->runner->step($id, false, null, $paged);
            self::assertFalse($first->done, 'two pages fill the 20 s step');
            // Another request is refreshing the credential when step 2 needs it.
            $held = $h->oauth?->tokens->tryLock('api');
            self::assertNotNull($held);
            $waited = $h->runner->step($id, false, null, $paged);

            self::assertNotNull($waited->retryAt);
            $state = $h->row($id)['fetchState'];
            self::assertIsArray($state);
            $part = $h->staged->partPath((string) $state['part']);
            self::assertSame(filesize($part), $state['partBytes'] ?? null, 'the waiting step records the part file');

            // The part file is lost before the next step: the download starts again rather than resuming short.
            unlink($part);
            $h->oauth?->tokens->release('api', $held['token']);
            $h->server->requests = [];
            $done = $h->runner->run($id, false, null, $paged);

            self::assertSame('{"items":[1,2,3]}', $h->stagedContent((string) $done->fetch?->stagedId));
            self::assertSame(self::API . '?page=1', $h->server->requests[0]['url'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    /**
     * A harness whose `api` credential is a connected OAuth sign-in holding `t1`, which a refresh replaces with `t2`.
     */
    private function oauthHarness(float $stepSeconds = 20.0): SourcesHarness
    {
        $h = new SourcesHarness(stepSeconds: $stepSeconds, oauth: true);
        self::assertNotNull($h->oauth);
        $h->oauth->signIn('api');
        $h->oauth->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $h->clock->now + 3600]);
        $h->oauth->protocol->onRefresh = static fn (): array => ['accessToken' => 't2', 'expiresAt' => 1_900_000_000];

        return $h;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function page(array $body): FakeResponse
    {
        return new FakeResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @param  array<string, mixed> $paging
     * @return array{format: string, records: ?string, paging: array<string, mixed>}
     */
    private static function paged(array $paging, ?string $records): array
    {
        $paged = Paging::of(['format' => 'json', 'records' => $records, 'paging' => $paging]);
        self::assertNotNull($paged);

        return $paged;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function json(string $url, array $body, array $headers = []): void
    {
        $this->h->server->on($url, new FakeResponse(
            200,
            $headers + ['Content-Type' => 'application/json'],
            (string) json_encode($body),
        ));
    }

    private static function jsonl(string $body): FakeResponse
    {
        return new FakeResponse(200, ['Content-Type' => 'application/x-ndjson'], $body);
    }

    /**
     * @return list<string>
     */
    private function urls(): array
    {
        return array_column($this->h->server->requests, 'url');
    }

    /**
     * @param array{format: string, records: ?string, paging: array<string, mixed>} $paged
     */
    private function failure(string $id, array $paged): ProviderError
    {
        try {
            $this->h->runner->run($id, false, null, $paged);
        } catch (ProviderError $e) {
            return $e;
        }
        self::fail('The fetch should have failed');
    }
}
