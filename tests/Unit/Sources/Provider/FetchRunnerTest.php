<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;

/**
 * Fetching a URL source in steps (spec U13-U17, plan P5, Review Focus 2).
 */
final class FetchRunnerTest extends TestCase
{
    private const URL = 'https://feeds.example.com/products.csv';

    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_conditional_fetch_unchanged_by_etag(): void
    {
        $this->h->server->serveFile(self::URL, new FakeFile("sku,name\nA-1,Lamp\n", 'v1', 'Tue, 01 Dec 2026 10:00:00 GMT'));
        $id = $this->h->source(self::URL);

        $first = $this->h->runner->run($id);
        self::assertTrue($first->done);
        self::assertTrue($first->changed);
        $stagedId = (string) $first->fetch?->stagedId;
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $stagedId);
        self::assertSame("sku,name\nA-1,Lamp\n", $this->h->stagedContent($stagedId));
        self::assertArrayNotHasKey('if-none-match', $this->h->server->requests[0]['headers']);

        $second = $this->h->runner->run($id);
        $sent = $this->h->server->requests[1]['headers'];
        self::assertSame('"v1"', $sent['if-none-match'] ?? null);
        self::assertSame('Tue, 01 Dec 2026 10:00:00 GMT', $sent['if-modified-since'] ?? null);
        self::assertTrue($second->done);
        self::assertFalse($second->changed);
        self::assertSame(304, $second->fetch?->status);
        self::assertSame($stagedId, $second->fetch?->stagedId);
        self::assertSame(0, $this->h->server->bodyBytesSent - strlen("sku,name\nA-1,Lamp\n"));
        self::assertSame([$stagedId], $this->h->stagedFiles());
        self::assertSame($stagedId, $this->h->row($id)['lastFetch']?->stagedId);
    }

    public function test_unchanged_by_hash_keeps_previous_file(): void
    {
        $file = $this->h->server->serveFile(self::URL, new FakeFile("a,b\n1,2\n"));
        $file->conditional = false;
        $id = $this->h->source(self::URL);

        $first = $this->h->runner->run($id);
        $stagedId = (string) $first->fetch?->stagedId;
        $second = $this->h->runner->run($id);

        self::assertFalse($second->changed);
        self::assertSame(200, $second->fetch?->status);
        self::assertSame($stagedId, $second->fetch?->stagedId);
        self::assertSame($first->fetch?->sha256, $second->fetch?->sha256);
        self::assertSame([$stagedId], $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
        self::assertSame("a,b\n1,2\n", $this->h->stagedContent($stagedId));
    }

    public function test_too_large_by_content_length_before_download(): void
    {
        $this->h->maxBytes = 100;
        $this->h->server->serveFile(self::URL, new FakeFile(str_repeat('x', 1000)));
        $id = $this->h->source(self::URL);

        $error = $this->failure($id);

        self::assertSame('TOO_LARGE', $error->errorCode);
        self::assertSame(413, $error->httpStatus);
        self::assertSame(0, $this->h->server->bodyBytesSent);
        self::assertSame('TOO_LARGE', $this->h->row($id)['lastError']['code'] ?? null);
        self::assertNull($this->h->row($id)['lastFetch']);
        self::assertSame([], $this->h->partFiles());
        self::assertSame([], $this->h->stagedFiles());
    }

    public function test_too_large_when_body_grows(): void
    {
        $this->h->maxBytes = 100;
        $file = $this->h->server->serveFile(self::URL, new FakeFile(str_repeat('x', 1000)));
        $file->length = false;
        $id = $this->h->source(self::URL);

        $error = $this->failure($id);

        self::assertSame('TOO_LARGE', $error->errorCode);
        self::assertLessThanOrEqual(100 + 64, $this->h->server->bodyBytesSent);
        self::assertNull($this->h->row($id)['lastFetch']);
        self::assertSame([], $this->h->partFiles());
        self::assertSame([], $this->h->stagedFiles());
    }

    public function test_resumes_after_a_partial_download_without_importing_it(): void
    {
        // A first fetch is staged.
        $file = $this->h->server->serveFile(self::URL, new FakeFile("old\n", 'v1'));
        $id = $this->h->source(self::URL);
        $old = (string) $this->h->runner->run($id)->fetch?->stagedId;

        // The feed changes and is slow: 20 bytes a second, so step 1 gets 400 of 1,000 bytes.
        $body = implode('', array_map(static fn (int $i): string => sprintf("%04d\n", $i), range(1, 200)));
        $file->body = $body;
        $file->etag = 'v2';
        $file->bytesPerSecond = 20.0;
        $step1 = $this->h->runner->step($id);
        self::assertFalse($step1->done);
        self::assertGreaterThan(0, $step1->bytes);
        self::assertLessThan(1000, $step1->bytes);

        // Step 2 is killed by max_execution_time after writing 150 more bytes: it leaves its lease and its bytes.
        $row = $this->h->row($id);
        $state = $row['fetchState'];
        self::assertIsArray($state);
        $part = $this->h->staged->partPath((string) $state['part']);
        $written = (int) filesize($part);
        file_put_contents($part, substr($body, $written, 150), FILE_APPEND);
        $this->h->sources->update($id, (int) $row['revision'], ['fetchState' => array_merge($state, [
            'step'          => (int) $state['step'] + 1,
            'stepStartedAt' => $this->h->clock->now,
            'lockUntil'     => $this->h->clock->now + 50.0,
        ])]);

        // Nothing partial is ever the source's file, and the lease keeps a second request out.
        self::assertSame($old, $this->h->row($id)['lastFetch']?->stagedId);
        self::assertSame("old\n", $this->h->stagedContent($old));
        $this->h->clock->advance(10.0);
        try {
            $this->h->runner->step($id);
            self::fail('A step ran while another held the lease');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_IN_PROGRESS', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        // Once the lease runs out, the next step resumes from the part file's size.
        $this->h->clock->advance(45.0);
        $file->bytesPerSecond = null;
        $done = $this->h->runner->step($id);
        $resumed = end($this->h->server->requests);
        self::assertSame('bytes=' . ($written + 150) . '-', $resumed['headers']['range'] ?? null);
        self::assertSame('"v2"', $resumed['headers']['if-range'] ?? null);
        self::assertTrue($done->done);
        self::assertTrue($done->changed);
        self::assertSame(1000, $done->fetch?->bytes);
        self::assertSame($body, $this->h->stagedContent((string) $done->fetch?->stagedId));
        self::assertSame(hash('sha256', $body), $done->fetch?->sha256);
        self::assertNull($this->h->staged->path($old), 'the replaced file is deleted');
        self::assertSame([], $this->h->partFiles());
        self::assertNull($this->h->row($id)['fetchState']);
    }

    public function test_a_step_that_outlived_its_lease_cannot_save(): void
    {
        $id = $this->h->source(self::URL);
        // Step 1 outlives its lease (hashing a large body, say), and step 2 takes the lease over the same part file
        // before step 1 saves. The takeover is written while step 1's request is under way.
        $this->h->server->on(self::URL, function () use ($id): FakeResponse {
            $row = $this->h->row($id);
            $state = $row['fetchState'];
            self::assertIsArray($state);
            $this->h->sources->update($id, (int) $row['revision'], ['fetchState' => array_merge($state, [
                'step'          => (int) $state['step'] + 1,
                'stepStartedAt' => $this->h->clock->now,
                'lockUntil'     => $this->h->clock->now + 50.0,
            ])]);
            return new FakeResponse(200, ['Content-Length' => '8'], "a,b\n1,2\n");
        });

        try {
            $this->h->runner->step($id);
            self::fail('A step whose lease was taken over saved its file');
        } catch (ProviderError $e) {
            self::assertSame('CONFLICT', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
        }

        $row = $this->h->row($id);
        self::assertNull($row['lastFetch']);
        self::assertNull($row['lastError'], 'the error belongs to the stale step');
        self::assertSame(2, $row['fetchState']['step'] ?? null, 'step 2 keeps its lease');
        self::assertSame([], $this->h->stagedFiles());
    }

    public function test_restarts_when_etag_changes_between_steps(): void
    {
        $v1 = str_repeat("v1-line\n", 125);
        $file = $this->h->server->serveFile(self::URL, new FakeFile($v1, 'v1', null, 20.0));
        $id = $this->h->source(self::URL);

        $step1 = $this->h->runner->step($id);
        self::assertFalse($step1->done);

        $v2 = str_repeat("v2-line-longer\n", 50);
        $file->body = $v2;
        $file->etag = 'v2';
        $file->bytesPerSecond = null;
        $step2 = $this->h->runner->step($id);

        $request = $this->h->server->requests[1]['headers'];
        self::assertSame('"v1"', $request['if-range'] ?? null);
        self::assertTrue($step2->done);
        self::assertTrue($step2->changed);
        self::assertSame($v2, $this->h->stagedContent((string) $step2->fetch?->stagedId));
        self::assertSame(strlen($v2), $step2->fetch?->bytes);
        self::assertSame('"v2"', $step2->fetch?->etag);
    }

    public function test_timeout_after_120s_of_summed_steps(): void
    {
        // 10,000 bytes at 10 bytes a second would take 1,000 s; each 20 s step resumes.
        $this->h->server->serveFile(self::URL, new FakeFile(str_repeat('y', 10_000), 'slow', null, 10.0));
        $id = $this->h->source(self::URL);

        for ($i = 1; $i <= 5; $i++) {
            self::assertFalse($this->h->runner->step($id)->done, 'step ' . $i);
        }
        try {
            $this->h->runner->step($id);
            self::fail('The sixth step should end the fetch at 120 s');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_FAILED', $e->errorCode);
            self::assertStringContainsString('120 s', $e->getMessage());
            self::assertSame(503, $e->httpStatus);
        }
        self::assertCount(6, $this->h->server->requests);
        $row = $this->h->row($id);
        self::assertSame('FETCH_FAILED', $row['lastError']['code'] ?? null);
        self::assertNull($row['lastFetch']);
        self::assertNull($row['fetchState']);
        self::assertSame([], $this->h->partFiles());
    }

    public function test_short_body_is_a_failure(): void
    {
        $file = $this->h->server->serveFile(self::URL, new FakeFile("first\n", 'v1'));
        $id = $this->h->source(self::URL);
        $first = $this->h->runner->run($id);

        $this->h->server->on(self::URL, new FakeResponse(200, [
            'Content-Type'   => 'text/csv',
            'Content-Length' => '100',
            'ETag'           => '"v2"',
        ], str_repeat('z', 100), null, 0.0, 60));
        unset($file);

        $error = $this->failure($id);

        self::assertSame('FETCH_FAILED', $error->errorCode);
        $row = $this->h->row($id);
        self::assertSame($first->fetch?->stagedId, $row['lastFetch']?->stagedId);
        self::assertSame($first->fetch?->sha256, $row['lastFetch']?->sha256);
        self::assertSame("first\n", $this->h->stagedContent((string) $first->fetch?->stagedId));
        self::assertCount(1, $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_a_server_that_cannot_resume_fails_with_timeout_naming_wp_cli(): void
    {
        $file = $this->h->server->serveFile(self::URL, new FakeFile(str_repeat('n', 10_000), 'v1', null, 100.0));
        $file->ranges = false;
        $id = $this->h->source(self::URL);

        $error = $this->failure($id);

        self::assertSame('TIMEOUT', $error->errorCode);
        self::assertSame(503, $error->httpStatus);
        self::assertStringContainsString('wp flux-importer fetch', $error->getMessage());
        self::assertSame([], $this->h->partFiles());
    }

    private function failure(string $id): ProviderError
    {
        try {
            $this->h->runner->run($id);
        } catch (ProviderError $e) {
            return $e;
        }
        self::fail('The fetch should have failed');
    }

    public function test_a_web_step_yields_after_25_seconds_when_the_server_can_resume(): void
    {
        // A host where one step may take the whole 120 s (P5), and a feed of 3,000 bytes at 50 bytes a second.
        $this->h->stepSeconds = 120.0;
        $body = str_repeat("0123456789\n", 272) . str_repeat('x', 8);
        $this->h->server->serveFile(self::URL, new FakeFile($body, 'v1', null, 50.0));
        $id = $this->h->source(self::URL);
        $start = $this->h->clock->now;

        $first = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS);

        self::assertSame(25.0, FetchRunner::WEB_YIELD_SECONDS);
        self::assertFalse($first->done, 'the step yields instead of running on');
        self::assertEqualsWithDelta($start + 25.0, $this->h->clock->now, 1.5);
        self::assertGreaterThan(1000, $first->bytes);
        self::assertLessThan(strlen($body), $first->bytes);
        $row = $this->h->row($id);
        self::assertIsArray($row['fetchState']);
        self::assertArrayNotHasKey('lockUntil', $row['fetchState'], 'a yielded step releases its lease');

        $this->h->server->requests = [];
        do {
            $outcome = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS);
        } while (! $outcome->done);
        self::assertTrue($outcome->changed);
        self::assertSame($body, $this->h->stagedContent((string) $outcome->fetch?->stagedId));
        self::assertSame('bytes=' . $first->bytes . '-', $this->h->server->requests[0]['headers']['range'] ?? null);
        self::assertSame('text/csv', $outcome->fetch?->contentType, 'the media type outlives the steps');
    }

    public function test_a_web_step_writes_its_first_chunk_before_it_yields(): void
    {
        // The body's first 64 bytes arrive after 25.6 s: a step that yielded before writing them would leave nothing
        // to resume from, start over each time and never finish.
        $this->h->stepSeconds = 120.0;
        $body = str_repeat('z', 200);
        $this->h->server->serveFile(self::URL, new FakeFile($body, 'v1', null, 2.5));
        $id = $this->h->source(self::URL);

        $first = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS);

        self::assertFalse($first->done);
        self::assertSame(64, $first->bytes);
        $this->h->server->requests = [];
        $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS);
        self::assertSame('bytes=64-', $this->h->server->requests[0]['headers']['range'] ?? null);
    }

    public function test_a_web_step_keeps_the_whole_step_when_the_server_cannot_resume(): void
    {
        $this->h->stepSeconds = 120.0;
        $body = str_repeat('y', 2000);
        $this->h->server->serveFile(self::URL, new FakeFile($body, 'v1', null, 50.0, false));
        $id = $this->h->source(self::URL);
        $start = $this->h->clock->now;

        $outcome = $this->h->runner->step($id, false, FetchRunner::WEB_YIELD_SECONDS);

        self::assertTrue($outcome->done, 'stopping it at 25 s would only fail it');
        self::assertTrue($outcome->changed);
        self::assertEqualsWithDelta($start + 40.0, $this->h->clock->now, 1.5);
    }
}
