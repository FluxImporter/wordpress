<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Url;

use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The URL provider's requests and failures (spec U11, U13, U19, U20; `connectors.md` §8.6-§8.7).
 */
final class UrlProviderTest extends TestCase
{
    private const RELAY = 'https://relay.example.com/v1/sources/products';

    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function relayErrors(): array
    {
        return [
            'a wrong token'        => [401, 'UNAUTHORIZED', 'Missing or wrong token'],
            'nothing staged yet'   => [503, 'NOT_STAGED', 'The first fetch of products has not finished'],
            'the database is down' => [503, 'CONNECT_FAILED', 'Could not connect to db.example.com:1433'],
        ];
    }

    #[DataProvider('relayErrors')]
    public function test_relay_error_body_code_and_message_shown(int $status, string $code, string $message): void
    {
        $this->h->server->serveFile(self::RELAY, new FakeFile("{\"sku\":\"A-1\"}\n", 'abc'));
        $id = $this->h->source(self::RELAY);
        $first = $this->h->runner->run($id);

        $this->h->server->on(self::RELAY, new FakeResponse($status, [
            'Content-Type' => 'application/json; charset=utf-8',
        ], json_encode(['error' => ['code' => $code, 'message' => $message]], JSON_THROW_ON_ERROR)));

        try {
            $this->h->runner->run($id, true);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('HTTP_ERROR', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
            self::assertSame(sprintf('The server answered HTTP %d: %s: %s', $status, $code, $message), $e->getMessage());
        }
        $row = $this->h->row($id);
        $error = $row['lastError'];
        self::assertIsArray($error);
        self::assertSame('HTTP_ERROR', $error['code']);
        self::assertSame($status, $error['status']);
        self::assertSame(['code' => $code, 'message' => $message], $error['remote']);
        self::assertSame($first->fetch?->stagedId, $row['lastFetch']?->stagedId, 'the last good fetch stays');
        self::assertCount(1, $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_the_media_type_is_kept_so_the_wizard_can_propose_a_format(): void
    {
        $rows = "{\"sku\":\"A-1\"}\n";
        $this->h->server->serveFile(
            self::RELAY,
            new FakeFile($rows, 'abc', null, null, true, true, true, 'Application/JSONL; charset=utf-8'),
        );
        $id = $this->h->source(self::RELAY);

        $first = $this->h->runner->run($id);
        self::assertSame('application/jsonl', $first->fetch?->contentType);
        self::assertSame('application/jsonl', $first->toArray()['contentType']);
        self::assertSame('application/jsonl', $this->h->row($id)['lastFetch']?->contentType);

        // A 304 names no type: the last fetch's stays.
        $again = $this->h->runner->run($id);
        self::assertFalse($again->changed);
        self::assertSame('application/jsonl', $again->fetch?->contentType);

        // No type, or one that isn't type/subtype, is none.
        $this->h->server->serveFile(self::RELAY, new FakeFile('a', 'def', null, null, true, true, true, 'jsonl'));
        self::assertNull($this->h->runner->run($id, true)->fetch?->contentType);
        self::assertArrayNotHasKey('contentType', $this->h->runner->run($id, true)->toArray());
    }

    public function test_a_failure_without_an_error_body_shows_the_status(): void
    {
        $this->h->server->on(self::RELAY, new FakeResponse(500, ['Content-Type' => 'text/html'], '<h1>Oops</h1>'));
        $id = $this->h->source(self::RELAY);

        try {
            $this->h->runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('The server answered HTTP 500', $e->getMessage());
        }
        $error = $this->h->row($id)['lastError'];
        self::assertIsArray($error);
        self::assertSame(500, $error['status']);
        self::assertArrayNotHasKey('remote', $error);
    }

    public function test_an_error_code_with_a_trailing_newline_is_not_shown(): void
    {
        $this->h->server->on(self::RELAY, new FakeResponse(401, ['Content-Type' => 'application/json'], json_encode(
            ['error' => ['code' => "UNAUTHORIZED\n", 'message' => 'Missing or wrong token']],
            JSON_THROW_ON_ERROR,
        )));
        $id = $this->h->source(self::RELAY);

        try {
            $this->h->runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('The server answered HTTP 401', $e->getMessage());
        }
        $error = $this->h->row($id)['lastError'];
        self::assertIsArray($error);
        self::assertArrayNotHasKey('remote', $error);
    }

    public function test_credential_header_is_sent_and_dropped_when_a_redirect_leaves_the_origin(): void
    {
        $this->h->credentials->set('relay-token', 'Bearer t0ken-value', 'header', 'Authorization');
        $this->h->server->on(self::RELAY, new FakeResponse(302, ['Location' => 'https://relay.example.com/v1/x']));
        $this->h->server->on('https://relay.example.com/v1/x', new FakeResponse(
            307,
            ['Location' => 'https://cdn.example.net/file.csv'],
        ));
        $this->h->server->serveFile('https://cdn.example.net/file.csv', new FakeFile("a\n"));
        $id = $this->h->source(self::RELAY, 'relay-token');

        $outcome = $this->h->runner->run($id);

        self::assertTrue($outcome->changed);
        $requests = $this->h->server->requests;
        self::assertCount(3, $requests);
        self::assertSame('Bearer t0ken-value', $requests[0]['headers']['authorization'] ?? null);
        self::assertSame('Bearer t0ken-value', $requests[1]['headers']['authorization'] ?? null);
        self::assertArrayNotHasKey('authorization', $requests[2]['headers']);
    }

    public function test_oauth_url_source_without_protocol_is_pro_required_with_no_requests(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->signIn('api');
            $h->oauth->connect('api', ['accessToken' => 't1', 'expiresAt' => (int) $h->clock->now + 3600]);
            $h->server->serveFile(self::RELAY, new FakeFile("a\n"));
            $id = $h->source(self::RELAY, 'api');
            OAuthProtocols::clear();

            try {
                $h->runner->run($id);
                self::fail('The fetch ran without Flux Importer Pro');
            } catch (ProviderError $e) {
                self::assertSame('PRO_REQUIRED', $e->errorCode);
                self::assertSame(403, $e->httpStatus);
            }
            self::assertSame([], $h->server->requests);
        } finally {
            $h->cleanup();
        }
    }

    public function test_oauth_bearer_sent_and_retried_once_after_401(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->signIn('api');
            $h->oauth->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $h->clock->now + 3600]);
            $h->oauth->protocol->onRefresh = static fn (): array => ['accessToken' => 't2', 'expiresAt' => 1_900_000_000];
            $calls = 0;
            $h->server->on(self::RELAY, static function () use (&$calls): FakeResponse {
                return 1 === ++$calls
                    ? new FakeResponse(401, ['Content-Type' => 'application/json'], '{"error":"expired"}')
                    : new FakeResponse(302, ['Location' => 'https://relay.example.com/v1/x']);
            });
            $h->server->serveFile('https://relay.example.com/v1/x', new FakeFile("a\n"));
            $id = $h->source(self::RELAY, 'api');

            $outcome = $h->runner->run($id);

            self::assertTrue($outcome->changed);
            self::assertSame(
                ['Bearer t1', 'Bearer t2', 'Bearer t2'],
                array_map(static fn (array $r): ?string => $r['headers']['authorization'] ?? null, $h->server->requests),
            );
            self::assertSame(1, $h->oauth->protocol->calls['refresh']);
        } finally {
            $h->cleanup();
        }
    }

    public function test_oauth_second_401_is_auth_failed(): void
    {
        $h = new SourcesHarness(oauth: true);
        try {
            self::assertNotNull($h->oauth);
            $h->oauth->signIn('api');
            $h->oauth->connect('api', ['accessToken' => 't1', 'refreshToken' => 'r1', 'expiresAt' => (int) $h->clock->now + 3600]);
            $h->oauth->protocol->onRefresh = static fn (): array => ['accessToken' => 't2', 'expiresAt' => 1_900_000_000];
            $h->server->on(self::RELAY, new FakeResponse(401));
            $id = $h->source(self::RELAY, 'api');

            try {
                $h->runner->run($id);
                self::fail('A second 401 was accepted');
            } catch (ProviderError $e) {
                self::assertSame('AUTH_FAILED', $e->errorCode);
                self::assertStringNotContainsString('t2', $e->getMessage());
            }
            self::assertCount(2, $h->server->requests);
            self::assertSame(1, $h->oauth->protocol->calls['refresh']);
        } finally {
            $h->cleanup();
        }
    }

    public function test_more_than_five_redirects_is_too_many_redirects(): void
    {
        for ($i = 0; $i <= 6; $i++) {
            $this->h->server->on('https://loop.example.com/' . $i, new FakeResponse(
                301,
                ['Location' => '/' . ($i + 1)],
            ));
        }
        $id = $this->h->source('https://loop.example.com/0');

        try {
            $this->h->runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('TOO_MANY_REDIRECTS', $e->errorCode);
        }
        self::assertCount(6, $this->h->server->requests);
    }

    public function test_no_response_headers_within_15_seconds_is_fetch_failed(): void
    {
        $this->h->server->on(self::RELAY, new FakeResponse(200, [], 'late', null, 16.0));
        $id = $this->h->source(self::RELAY);

        try {
            $this->h->runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_FAILED', $e->errorCode);
            self::assertSame('No response within 15 s', $e->getMessage());
        }
    }

    public function test_a_compressed_body_is_refused(): void
    {
        $this->h->server->on(self::RELAY, new FakeResponse(200, ['Content-Encoding' => 'gzip'], (string) gzencode('a')));
        $id = $this->h->source(self::RELAY);

        try {
            $this->h->runner->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('FETCH_FAILED', $e->errorCode);
        }
        self::assertSame([], $this->h->stagedFiles());
    }
}
