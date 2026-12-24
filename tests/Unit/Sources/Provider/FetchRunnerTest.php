<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use Closure;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\DeclaresLimits;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\FileFields;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Url\UrlProvider;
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

    public function test_a_step_killed_after_staging_starts_the_download_again(): void
    {
        // A connector that resumes as Airtable, Ghost, Google Sheets and Notion do: each step cuts the part file to the
        // bytes its cursor counted (making it when it is missing) and appends a page; the second page ends the fetch.
        $provider = self::provider('paged', static function (FetchStepInput $in): FetchStepResult {
            $page = (int) ($in->cursor['page'] ?? 0) + 1;
            $bytes = (int) ($in->cursor['bytes'] ?? 0);
            clearstatcache(true, $in->partPath);
            if (0 === $bytes || ! is_file($in->partPath)) {
                file_put_contents($in->partPath, '');
            } else {
                $handle = fopen($in->partPath, 'r+b');
                self::assertNotFalse($handle);
                ftruncate($handle, $bytes);
                fclose($handle);
            }
            file_put_contents($in->partPath, sprintf("{\"page\":%d}\n", $page), FILE_APPEND);
            clearstatcache(true, $in->partPath);
            if ($page < 2) {
                return FetchStepResult::more(['page' => $page, 'bytes' => (int) filesize($in->partPath)]);
            }
            return FetchStepResult::changed(new LastFetch(
                LastFetch::iso($in->now()),
                200,
                null,
                null,
                (string) hash_file('sha256', $in->partPath),
                (int) filesize($in->partPath),
                '',
            ));
        });
        $id = $this->connectorSource('paged');
        $runner = $this->runnerWith([$provider]);
        self::assertFalse($runner->step($id)->done);

        // Step 2 writes the second page and the runner stages the part file, then PHP's time limit kills the request
        // before the row is saved: the row still holds step 1's cursor, and the part file is gone.
        $row = $this->h->row($id);
        $state = $row['fetchState'];
        self::assertIsArray($state);
        $part = $this->h->staged->partPath((string) $state['part']);
        file_put_contents($part, "{\"page\":2}\n", FILE_APPEND);
        $this->h->sources->update($id, (int) $row['revision'], ['fetchState' => array_merge($state, [
            'step'          => (int) $state['step'] + 1,
            'stepStartedAt' => $this->h->clock->now,
            'stepSeconds'   => 20.0,
            'lockUntil'     => $this->h->clock->now + 50.0,
        ])]);
        $this->h->staged->stage($part);

        // Once the lease runs out, the rerun can't resume from the cursor: the first page would be missing.
        $this->h->clock->advance(55.0);
        $outcome = $runner->run($id);

        self::assertTrue($outcome->changed);
        $expected = "{\"page\":1}\n{\"page\":2}\n";
        self::assertSame($expected, $this->h->stagedContent((string) $outcome->fetch?->stagedId));
        self::assertSame(strlen($expected), $outcome->fetch?->bytes);
        self::assertNull($this->h->row($id)['fetchState']);
    }

    public function test_previous_file_is_the_staged_file_s_path_and_null_without_previous(): void
    {
        // Notion reuses unchanged pages' content from its last output (connectors.md §4.2).
        $seen = [];
        $body = "{\"_id\":\"a\"}\n";
        $provider = self::provider('fake', static function (FetchStepInput $in) use (&$seen, &$body): FetchStepResult {
            $path = $in->previousFile();
            $seen[] = [$path, null === $path ? null : file_get_contents($path)];
            return self::staging($in, $body);
        });
        $id = $this->connectorSource('fake');
        $runner = $this->runnerWith([$provider]);

        $first = $runner->run($id);
        self::assertSame([null, null], $seen[0], 'no previous fetch');

        $firstPath = $this->h->staged->path((string) $first->fetch?->stagedId);
        self::assertNotNull($firstPath);
        $body = "{\"_id\":\"b\"}\n";
        $runner->run($id);
        self::assertSame([$firstPath, "{\"_id\":\"a\"}\n"], $seen[1]);

        $runner->run($id, true);
        self::assertSame([null, null], $seen[2], 'never with force');

        $last = (string) $this->h->row($id)['lastFetch']?->stagedId;
        unlink((string) $this->h->staged->path($last));
        $runner->run($id);
        self::assertSame([null, null], $seen[3], 'not when the file is gone');
    }

    public function test_every_step_is_told_which_source_it_reads(): void
    {
        $seen = [];
        $provider = self::provider('fake', static function (FetchStepInput $in) use (&$seen): FetchStepResult {
            $seen[] = $in->sourceId;
            return null === $in->cursor ? FetchStepResult::more(['page' => 2]) : self::staging($in, "{}\n");
        });
        $id = $this->connectorSource('fake');

        $this->runnerWith([$provider])->run($id);

        self::assertSame([$id, $id], $seen);
    }

    public function test_a_provider_s_total_seconds_sets_the_limit_and_271_is_refused(): void
    {
        // Each step takes 20 s and asks for more until its eighth: 160 s in all, past the default 120 s.
        $clock = $this->h->clock;
        $slow = static function (array &$limits) use ($clock): Closure {
            return static function (FetchStepInput $in) use (&$limits, $clock): FetchStepResult {
                $limits[] = [$in->limits->totalSeconds, $in->limits->remainingSeconds()];
                $clock->advance(20.0);
                $step = (int) ($in->cursor['step'] ?? 0) + 1;
                return 8 === $step ? self::staging($in, "done\n") : FetchStepResult::more(['step' => $step]);
            };
        };
        $notionLimits = [];
        $notion = self::provider('notion', $slow($notionLimits), 240);
        $plainLimits = [];
        $plain = self::provider('plain', $slow($plainLimits));
        $tooLong = self::provider('too-long', $slow($plainLimits), 271);
        $tooShort = self::provider('too-short', $slow($plainLimits), 119);
        $GLOBALS['wp_test_calls']['_doing_it_wrong'] = [];
        $runner = $this->runnerWith([$notion, $plain, $tooLong, $tooShort]);

        $outcome = $runner->run($this->connectorSource('notion'));
        self::assertTrue($outcome->changed);
        self::assertSame(8, $outcome->step);
        self::assertSame([240, 240.0], $notionLimits[0]);
        self::assertSame([240, 100.0], $notionLimits[7]);

        try {
            $runner->run($this->connectorSource('plain'));
            self::fail('A provider without a declared total stops at 120 s');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_FAILED', $e->errorCode);
            self::assertStringContainsString('120 s', $e->getMessage());
        }
        self::assertSame(120, $plainLimits[0][0]);

        // Refused when it registers, so its sources can't fetch (connectors.md §6).
        foreach (['too-long', 'too-short'] as $kind) {
            try {
                $runner->run($this->connectorSource($kind));
                self::fail($kind . ' should not be registered');
            } catch (ProviderError $e) {
                self::assertSame('PROVIDER_MISSING', $e->errorCode);
            }
        }
        $wrong = array_column($GLOBALS['wp_test_calls']['_doing_it_wrong'], 'message');
        self::assertSame([
            'The source provider kind &quot;too-long&quot; declares a total of 271 s; it must be from 120 to 270 s',
            'The source provider kind &quot;too-short&quot; declares a total of 119 s; it must be from 120 to 270 s',
        ], $wrong);
    }

    public function test_a_fetch_s_warnings_from_every_step_are_kept_on_its_last_fetch(): void
    {
        // connectors.md D49: a step ending with more to do keeps its warnings for the fetch's end.
        $seen = [];
        $provider = self::provider('shop', static function (FetchStepInput $in) use (&$seen): FetchStepResult {
            $seen[] = $in->previous;
            if (null === $in->cursor) {
                return FetchStepResult::more(['page' => 2])->withWarnings(['Shopify answered with API version 2027-01']);
            }
            return self::staging($in, "{\"_id\":\"a\"}\n")->withWarnings(['Collection a has more than 250 products']);
        });
        $id = $this->connectorSource('shop');
        $runner = $this->runnerWith([$provider]);

        $outcome = $runner->run($id);
        $expected = ['Shopify answered with API version 2027-01', 'Collection a has more than 250 products'];
        self::assertSame($expected, $outcome->fetch?->warnings);
        self::assertSame($expected, $this->h->row($id)['lastFetch']?->warnings);
        self::assertSame($expected, $this->h->row($id)['lastFetch']?->toArray()['warnings'] ?? null);

        // The next fetch's previous doesn't carry them, and an unchanged fetch keeps only its own.
        $provider2 = self::provider('shop', static function (FetchStepInput $in) use (&$seen): FetchStepResult {
            $seen[] = $in->previous;
            return FetchStepResult::unchanged($in->previous ?? throw new \LogicException('no previous'));
        });
        $outcome = $this->runnerWith([$provider2])->run($id);
        self::assertNull(end($seen)?->warnings);
        self::assertNull($outcome->fetch?->warnings);
        self::assertNull($this->h->row($id)['lastFetch']?->warnings);
        self::assertArrayNotHasKey('warnings', (array) $this->h->row($id)['lastFetch']?->toArray());
    }

    public function test_a_fetch_keeps_at_most_20_warnings_each_cut_to_500_characters(): void
    {
        $many = array_map(static fn (int $i): string => 'warning ' . $i, range(0, 24));
        $provider = self::provider('shop', static fn (FetchStepInput $in): FetchStepResult
            => self::staging($in, "x\n")->withWarnings([str_repeat('é', 600), '', '  ', ...$many]));
        $id = $this->connectorSource('shop');

        $warnings = $this->runnerWith([$provider])->run($id)->fetch?->warnings ?? [];
        self::assertCount(20, $warnings);
        self::assertSame(str_repeat('é', 500), $warnings[0]);
        self::assertSame('warning 0', $warnings[1]);
        self::assertSame('warning 18', $warnings[19]);
    }

    /**
     * A provider of another kind whose steps run `$step`, declaring `$totalSeconds` when given (`DeclaresLimits`).
     *
     * @param Closure(FetchStepInput): FetchStepResult $step
     */
    private static function provider(string $kind, Closure $step, ?int $totalSeconds = null): SourceProviderInterface
    {
        if (null === $totalSeconds) {
            return new class ($kind, $step) implements SourceProviderInterface {
                public function __construct(private readonly string $kind, private readonly Closure $step)
                {
                }

                public function kind(): string
                {
                    return $this->kind;
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    return ($this->step)($in);
                }
            };
        }

        return new class ($kind, $step, $totalSeconds) implements SourceProviderInterface, DeclaresLimits {
            public function __construct(
                private readonly string $kind,
                private readonly Closure $step,
                private readonly int $totalSeconds
            ) {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return ($this->step)($in);
            }

            public function totalSeconds(): int
            {
                return $this->totalSeconds;
            }
        };
    }

    /**
     * Writes `$body` as the whole output and says it changed.
     */
    private static function staging(FetchStepInput $in, string $body): FetchStepResult
    {
        file_put_contents($in->partPath, $body);

        return FetchStepResult::changed(new LastFetch(
            LastFetch::iso($in->now()),
            200,
            null,
            null,
            hash('sha256', $body),
            strlen($body),
            '',
        ));
    }

    private function connectorSource(string $kind): string
    {
        $row = $this->h->sources->create(['name' => 'Connector ' . $kind, 'kind' => $kind, 'config' => ['x' => '1']]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    /**
     * A runner over the harness with `$providers` registered.
     *
     * @param list<SourceProviderInterface> $providers
     */
    private function runnerWith(array $providers): FetchRunner
    {
        return new FetchRunner(
            $this->h->sources,
            new ProviderRegistry(new UrlProvider(new UrlGuard(false), $this->h->server), $providers),
            $this->h->credentials,
            $this->h->staged,
            $this->h->clock->reader(),
            static fn (): float => 20.0,
            static fn (): int => 1_000_000,
        );
    }

    public function test_waiter_yields_with_retry_at_not_sleep(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->signIn('api');
            $h->oauth->connect('api', ['accessToken' => 'old-access', 'refreshToken' => 'old-refresh', 'expiresAt' => (int) $h->clock->now - 5]);
            $h->server->serveFile(self::URL, new FakeFile("a\n"));
            $id = $h->source(self::URL, 'api');
            // Another request is refreshing the credential.
            $held = $h->oauth->tokens->tryLock('api');
            self::assertNotNull($held);
            $now = $h->clock->now;

            $outcome = $h->runner->step($id);

            self::assertFalse($outcome->done);
            self::assertSame($now + 2.0, $outcome->retryAt);
            self::assertSame($now, $h->clock->now, 'the step did not sleep');
            self::assertSame([], $h->slept);
            self::assertSame([], $h->server->requests);
            self::assertSame(0, $h->oauth->protocol->calls['refresh']);
            // Epoch seconds for the CLI and the Scheduler; seconds from now for the admin's fetch loop.
            self::assertSame($now + 2.0, $outcome->toArray()['retryAt'] ?? null);
            self::assertSame(2.0, $outcome->toArray()['retryAfter'] ?? null);
            $state = $h->row($id)['fetchState'];
            self::assertIsArray($state);
            self::assertArrayNotHasKey('lockUntil', $state, 'the lease is given up');

            // Once the other request is done, run() goes on and fetches with the stored token.
            $h->oauth->tokens->release('api', $held['token']);
            $h->oauth->connect('api', ['accessToken' => 'their-access', 'expiresAt' => (int) $h->clock->now + 3600]);
            $done = $h->runner->run($id);
            self::assertTrue($done->changed);
            self::assertSame('Bearer their-access', $h->server->requests[0]['headers']['authorization'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    public function test_run_waits_for_retry_at(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->signIn('api');
            $h->oauth->connect('api', ['accessToken' => 'old-access', 'refreshToken' => 'old-refresh', 'expiresAt' => (int) $h->clock->now - 5]);
            $h->server->serveFile(self::URL, new FakeFile("a\n"));
            $id = $h->source(self::URL, 'api');
            $held = $h->oauth->tokens->tryLock('api');
            self::assertNotNull($held);
            $steps = 0;

            $outcome = $h->runner->run($id, false, function () use ($h, $held, &$steps): void {
                if (1 === ++$steps) {
                    $h->oauth?->tokens->release('api', $held['token']);
                }
            });

            self::assertTrue($outcome->done);
            self::assertSame([2.0], $h->slept);
            self::assertSame(1, $h->oauth->protocol->calls['refresh']);
            self::assertSame('Bearer new-access', $h->server->requests[0]['headers']['authorization'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    public function test_a_connector_gets_oauth_credentials_as_token_sources_with_kind_and_profile(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->credentials->setOAuth('sheets', 'oauth2-code', ['profile' => 'google', 'clientId' => 'test-google-client-not-real'], 'test-google-secret-not-real');
            $h->oauth->connect('sheets', ['accessToken' => 'test-google-access-not-real', 'expiresAt' => (int) $h->clock->now + 3600]);
            $h->credentials->set('proxy', 'test-proxy-secret-not-real', 'secret');
            $seen = [];
            $provider = self::provider('sheets', static function (FetchStepInput $in) use (&$seen): FetchStepResult {
                $token = $in->tokens()['account'] ?? null;
                $seen = [
                    'secrets' => $in->secrets,
                    'tokens'  => array_keys($in->tokens()),
                    'kind'    => $token?->kind(),
                    'profile' => $token?->profile(),
                    'token'   => $token?->get(),
                ];
                return self::staging($in, "{\"_id\":\"a\"}\n");
            });
            $row = $h->sources->create(['name' => 'Sheet', 'kind' => 'sheets', 'config' => ['credentials' => ['account' => 'sheets', 'proxy' => 'proxy']]]);
            self::assertIsArray($row);
            $runner = new FetchRunner(
                $h->sources,
                new ProviderRegistry(new UrlProvider(new UrlGuard(false), $h->server), [$provider]),
                $h->credentials,
                $h->staged,
                $h->clock->reader(),
                static fn (): float => 20.0,
                static fn (): int => 1_000_000,
                $h->oauth->tokens,
            );

            $runner->run((string) $row['id']);

            self::assertSame([
                'secrets' => ['proxy' => 'test-proxy-secret-not-real'],
                'tokens'  => ['account'],
                'kind'    => 'oauth2-code',
                'profile' => 'google',
                'token'   => 'test-google-access-not-real',
            ], $seen);
        } finally {
            $h->cleanup();
        }
    }

    /**
     * Stages `$body` as a file field's upload, as `sources/files` does, and returns the config value.
     *
     * @return array{uploadId: string, name: string, bytes: int, sha256: string}
     */
    private function upload(FetchRunner $runner, string $body, string $name = 'blog.WordPress.2026-12-01.xml'): array
    {
        $from = $this->h->dir . '/incoming-' . bin2hex(random_bytes(4));
        file_put_contents($from, $body);

        return $runner->files()->stage($from, $name, static fn (string $a, string $b): bool => rename($a, $b));
    }

    /**
     * A source of `$kind` whose config holds `$config`.
     *
     * @param array<string, mixed> $config
     */
    private function sourceWith(string $kind, array $config, string $name = 'WXR'): string
    {
        $row = $this->h->sources->create(['name' => $name, 'kind' => $kind, 'config' => $config]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    public function test_a_file_field_s_upload_is_a_path_the_provider_reads_twice(): void
    {
        // connectors.md §4.2: the WXR reader makes two passes over the upload.
        $reads = [];
        $provider = self::provider('wxr', static function (FetchStepInput $in) use (&$reads): FetchStepResult {
            $path = $in->file('file');
            $reads[] = [$path, file_get_contents($path), file_get_contents($in->file('file'))];
            return self::staging($in, "{\"_id\":1}\n");
        });
        $runner = $this->runnerWith([$provider]);
        $value = $this->upload($runner, '<rss>export</rss>');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $value['uploadId']);
        self::assertSame('blog.WordPress.2026-12-01.xml', $value['name']);
        self::assertSame(17, $value['bytes']);
        self::assertSame(hash('sha256', '<rss>export</rss>'), $value['sha256']);

        $outcome = $runner->run($this->sourceWith('wxr', ['mode' => 'wxr', 'file' => $value]));

        self::assertTrue($outcome->changed);
        self::assertSame($this->h->dir . '/flux-importer/fields/' . $value['uploadId'], $reads[0][0]);
        self::assertSame(['<rss>export</rss>', '<rss>export</rss>'], [$reads[0][1], $reads[0][2]]);
        foreach (['index.php', '.htaccess', 'web.config'] as $guard) {
            self::assertFileExists($this->h->dir . '/flux-importer/fields/' . $guard);
        }
        self::assertStringNotContainsString(
            $value['uploadId'],
            implode(',', $this->h->stagedFiles()),
            'an upload is not a fetch output',
        );
    }

    public function test_a_file_field_without_an_upload_fails_only_when_the_provider_reads_it(): void
    {
        // connectors.md §2.8 "Not required by the core": the wordpress form's file in rest mode has no upload.
        $rest = self::provider('wp-rest', static fn (FetchStepInput $in): FetchStepResult => self::staging($in, "{}\n"));
        $wxr = self::provider('wp-wxr', static function (FetchStepInput $in): FetchStepResult {
            $in->file('file');
            return self::staging($in, "{}\n");
        });
        $runner = $this->runnerWith([$rest, $wxr]);

        self::assertTrue($runner->run($this->sourceWith('wp-rest', ['mode' => 'rest'], 'REST'))->changed);

        $id = $this->sourceWith('wp-wxr', ['mode' => 'wxr'], 'No upload');
        try {
            $runner->run($id);
            self::fail('A field with no upload is BAD_CONFIG when read');
        } catch (ProviderError $e) {
            self::assertSame('BAD_CONFIG', $e->errorCode);
            self::assertSame('Upload the file again', $e->getMessage());
            self::assertSame(400, $e->httpStatus);
        }
        self::assertSame('BAD_CONFIG', $this->h->row($id)['lastError']['code'] ?? null);
    }

    public function test_an_upload_that_is_gone_or_does_not_match_its_record_is_bad_config(): void
    {
        $provider = self::provider('wxr', static function (FetchStepInput $in): FetchStepResult {
            $in->file('file');
            return self::staging($in, "{}\n");
        });
        $plain = self::provider('plain', static fn (FetchStepInput $in): FetchStepResult => self::staging($in, "{}\n"));
        $runner = $this->runnerWith([$provider, $plain]);
        $good = $this->upload($runner, 'one');
        $gone = $this->upload($runner, 'two');
        unlink($this->h->dir . '/flux-importer/fields/' . $gone['uploadId']);
        $fetched = $runner->run($this->connectorSource('plain'))->fetch;
        self::assertNotNull($fetched);
        $edited = $this->upload($runner, 'three');
        file_put_contents($this->h->dir . '/flux-importer/fields/' . $edited['uploadId'], 'three!');

        $cases = [
            'gone'                      => $gone,
            'another sha256'            => ['sha256' => hash('sha256', 'other')] + $good,
            'another size'              => ['bytes' => 4] + $good,
            'a fetch output'            => ['uploadId' => $fetched->stagedId, 'bytes' => $fetched->bytes, 'sha256' => $fetched->sha256] + $good,
            'an id never staged'        => ['uploadId' => str_repeat('a', 32)] + $good,
            'not an id'                 => ['uploadId' => '../staged/' . $fetched->stagedId] + $good,
            'the file changed on disk'  => $edited,
            'not an object'             => 'blog.xml',
        ];
        foreach ($cases as $why => $value) {
            try {
                $runner->run($this->sourceWith('wxr', ['file' => $value], 'Case ' . $why), true);
                self::fail($why . ': expected BAD_CONFIG');
            } catch (ProviderError $e) {
                self::assertSame(['BAD_CONFIG', 'Upload the file again'], [$e->errorCode, $e->getMessage()], $why);
            }
        }
        self::assertTrue($runner->run($this->sourceWith('wxr', ['file' => $good], 'Good'))->changed);
    }

    public function test_the_picker_reader_opens_an_unsaved_upload_and_refuses_others(): void
    {
        // connectors.md §2.8 "The picker reader": FileFields::pickerPath for Pro's picker routes, on this site's folder.
        $GLOBALS['wp_test_uploads_base'] = $this->h->dir;
        try {
            $runner = $this->runnerWith([]);
            $value = $this->upload($runner, '<rss/>');

            self::assertSame('<rss/>', file_get_contents(FileFields::pickerPath($value)));
            foreach ([['sha256' => str_repeat('0', 64)] + $value, null, ['uploadId' => $value['uploadId']]] as $i => $bad) {
                try {
                    FileFields::pickerPath($bad);
                    self::fail('case ' . $i . ' should be refused');
                } catch (ProviderError $e) {
                    self::assertSame(['BAD_CONFIG', 400], [$e->errorCode, $e->httpStatus]);
                }
            }
        } finally {
            unset($GLOBALS['wp_test_uploads_base']);
        }
    }

    public function test_another_site_s_upload_is_refused(): void
    {
        // connectors.md §2.8: each site of a network has its own uploads folder, so an upload staged on one is gone on
        // another, even with its exact value.
        $runner = $this->runnerWith([]);
        $value = $this->upload($runner, '<rss/>');
        $otherSite = $this->h->dir . '/sites/2';
        mkdir($otherSite, 0777, true);
        $other = new FileFields($otherSite, $this->h->sources);

        self::assertNotNull($runner->files()->path($value));
        self::assertNull($other->path($value));
        try {
            $other->resolve($value);
            self::fail('another site\'s upload should be refused');
        } catch (ProviderError $e) {
            self::assertSame(['BAD_CONFIG', 'Upload the file again'], [$e->errorCode, $e->getMessage()]);
        }
    }

    public function test_an_upload_is_kept_while_a_source_names_it_and_deleted_when_replaced_or_unsaved_for_a_day(): void
    {
        // connectors.md §2.8 "Retention".
        $runner = $this->runnerWith([]);
        $files = $runner->files();
        $path = fn (array $v): string => $this->h->dir . '/flux-importer/fields/' . $v['uploadId'];
        $old = $this->upload($runner, 'old');
        $new = $this->upload($runner, 'new');
        $shared = $this->upload($runner, 'shared');
        $id = $this->sourceWith('wxr', ['file' => $old, 'other' => $shared]);
        $this->sourceWith('wxr', ['file' => $shared], 'Another');

        // Replaced (once the source is saved): the old upload goes; one another source still names stays.
        $this->h->sources->update($id, (int) $this->h->row($id)['revision'], ['config' => ['file' => $new]]);
        $files->release(['file' => $old, 'other' => $shared], ['file' => $new]);
        self::assertFileDoesNotExist($path($old));
        self::assertFileDoesNotExist($path($old) . '.json');
        self::assertFileExists($path($shared));
        self::assertFileExists($path($new));

        // Unsaved for 24 hours: swept; a younger one and a named one stay, however old.
        $this->h->clock->advance(3600.0);
        $young = $this->upload($runner, 'young');
        $unsaved = $this->upload($runner, 'unsaved');
        $this->h->clock->advance(86400.0 - 3600.0 + 1.0);
        self::assertSame(0, $files->sweep());
        $this->h->clock->advance(3600.0);
        self::assertSame(2, $files->sweep());
        self::assertFileDoesNotExist($path($unsaved));
        self::assertFileDoesNotExist($path($young));
        self::assertFileExists($path($new));
        self::assertFileExists($path($shared));

        // The source deleted: its upload goes.
        self::assertTrue($this->h->sources->delete($id, (int) $this->h->row($id)['revision']));
        $files->release(['file' => $new], null);
        self::assertFileDoesNotExist($path($new));
    }
}
