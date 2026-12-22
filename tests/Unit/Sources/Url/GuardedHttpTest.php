<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Url;

use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\GuardedHttp;
use FluxImporter\Sources\Url\TransportResult;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\FakeServer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Guarded HTTP for extensions (connectors.md §4.2, Wave 3 design appendix §3.1): a host the user typed, such as an S3
 * endpoint or a GraphQL URL, gets the URL source's checks, is pinned to the address checked, and never redirects.
 */
final class GuardedHttpTest extends TestCase
{
    private const PUBLIC_IP = '93.184.216.34';

    private FakeClock $clock;

    private FakeServer $server;

    /** @var array<string, list<string>> */
    private array $hosts = [];

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->server = new FakeServer($this->clock);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_test_environment_type']);
    }

    public function test_a_name_that_resolves_to_a_private_address_is_refused_before_the_transport_is_called(): void
    {
        $this->hosts['graphql.example.com'] = ['10.0.0.5'];

        $error = $this->refusal('POST', 'https://graphql.example.com/graphql');

        self::assertSame('URL_BLOCKED', $error->errorCode);
        self::assertSame('graphql.example.com resolves to an address that is not public', $error->getMessage());
        self::assertSame([], $this->server->requests);
    }

    public function test_169_254_169_254_is_refused(): void
    {
        $error = $this->refusal('GET', 'http://169.254.169.254/latest/meta-data/');

        self::assertSame('URL_BLOCKED', $error->errorCode);
        self::assertSame([], $this->server->requests);
    }

    public function test_blocked_names_and_urls_the_url_source_refuses_are_refused(): void
    {
        foreach (
            [
                'http://localhost:9000/',
                'http://metadata.google.internal/computeMetadata/v1/',
                'https://user:pass@s3.example.com/',
                'ftp://s3.example.com/',
                'https://s3.example.com/' . str_repeat('a', 2048),
            ] as $url
        ) {
            $error = $this->refusal('GET', $url);
            self::assertSame('URL_BLOCKED', $error->errorCode, $url);
        }
        self::assertSame([], $this->server->requests);
    }

    public function test_a_name_that_does_not_resolve_is_a_fetch_failure(): void
    {
        $this->hosts['gone.example.com'] = [];

        $error = $this->refusal('GET', 'https://gone.example.com/');

        self::assertSame('FETCH_FAILED', $error->errorCode);
        self::assertSame([], $this->server->requests);
    }

    public function test_private_addresses_are_allowed_where_the_site_allows_private_networks(): void
    {
        // A `local` or `development` site (`UrlGuard::forSite()`): MinIO on the Docker bridge, for instance.
        $GLOBALS['wp_test_environment_type'] = 'local';
        $this->hosts['minio.test'] = ['172.17.0.1'];
        $this->server->on('http://minio.test:9400/', new FakeResponse(200, [], '<ListAllMyBucketsResult/>'));
        $http = new GuardedHttp(
            UrlGuard::forSite(fn (string $host): array => $this->hosts[$host] ?? [self::PUBLIC_IP]),
            $this->server,
        );

        $result = $http->request('GET', 'http://minio.test:9400/', [], null, $this->in(10.0), $this->in(10.0), static fn (): bool => true, static fn (): bool => true);

        self::assertSame(TransportResult::COMPLETE, $result->outcome);
        self::assertSame('172.17.0.1', $this->server->requests[0]['ip']);
    }

    public function test_the_site_s_guarded_http_uses_the_site_s_guard(): void
    {
        $GLOBALS['wp_test_environment_type'] = 'production';

        $error = null;
        try {
            GuardedHttp::forSite()->request('GET', 'http://127.0.0.1:9400/', [], null, 1.0, 1.0, static fn (): bool => true, static fn (): bool => true);
        } catch (ProviderError $e) {
            $error = $e;
        }

        self::assertSame('URL_BLOCKED', $error?->errorCode);
    }

    public function test_a_redirect_is_returned_not_followed(): void
    {
        $this->server->on('https://s3.example.com/bucket/key', new FakeResponse(301, [
            'Location' => 'http://169.254.169.254/latest/meta-data/',
        ], '<Error><Code>PermanentRedirect</Code></Error>'));
        $status = 0;
        $head = [];
        $body = '';

        $result = $this->http()->request(
            'GET',
            'https://s3.example.com/bucket/key',
            [],
            null,
            $this->in(10.0),
            $this->in(10.0),
            static function (int $s, array $h) use (&$status, &$head): bool {
                $status = $s;
                $head = $h;
                return true;
            },
            static function (string $chunk) use (&$body): bool {
                $body .= $chunk;
                return true;
            },
        );

        self::assertSame(TransportResult::COMPLETE, $result->outcome);
        self::assertSame(301, $status);
        self::assertSame('http://169.254.169.254/latest/meta-data/', $head['location'] ?? null);
        self::assertSame('<Error><Code>PermanentRedirect</Code></Error>', $body);
        self::assertCount(1, $this->server->requests, 'the Location is never requested');
    }

    public function test_post_sends_the_body_with_the_pinned_address(): void
    {
        $query = '{"query":"{ products(first: 2) { edges { node { id } } } }"}';
        $this->server->on('https://graphql.example.com/graphql', new FakeResponse(200, [
            'Content-Type' => 'application/graphql-response+json',
        ], '{"data":{"products":{"edges":[]}}}'));
        $hosts = ['graphql.example.com' => [self::PUBLIC_IP, '2606:2800:220:1::1']];
        $http = new GuardedHttp(new UrlGuard(false, static fn (string $host): array => $hosts[$host] ?? []), $this->server);
        $body = '';

        $result = $http->request(
            'POST',
            'https://graphql.example.com/graphql',
            ['Content-Type' => 'application/json', 'Authorization' => 'Bearer t0ken'],
            $query,
            $this->in(10.0),
            $this->in(10.0),
            static fn (): bool => true,
            static function (string $chunk) use (&$body): bool {
                $body .= $chunk;
                return true;
            },
        );

        self::assertSame(TransportResult::COMPLETE, $result->outcome);
        self::assertSame('{"data":{"products":{"edges":[]}}}', $body);
        self::assertCount(1, $this->server->requests);
        $sent = $this->server->requests[0];
        self::assertSame('POST', $sent['method']);
        self::assertSame($query, $sent['body']);
        self::assertSame('https://graphql.example.com/graphql', $sent['url']);
        self::assertSame(['graphql.example.com', self::PUBLIC_IP, 443], [$sent['host'], $sent['ip'], $sent['port']]);
        self::assertSame(['content-type' => 'application/json', 'authorization' => 'Bearer t0ken'], $sent['headers']);
    }

    public function test_a_get_sends_no_body(): void
    {
        $this->server->on('https://s3.example.com/?list-type=2', new FakeResponse(200, [], '<ListBucketResult/>'));

        $this->http()->request('get', 'https://s3.example.com/?list-type=2', [], null, $this->in(10.0), $this->in(10.0), static fn (): bool => true, static fn (): bool => true);

        self::assertSame(['GET', null], [$this->server->requests[0]['method'], $this->server->requests[0]['body']]);
    }

    public function test_only_get_and_post_are_sent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('GET or POST');

        try {
            $this->http()->request('DELETE', 'https://s3.example.com/bucket/key', [], null, $this->in(10.0), $this->in(10.0), static fn (): bool => true, static fn (): bool => true);
        } finally {
            self::assertSame([], $this->server->requests);
        }
    }

    public function test_a_get_with_a_body_is_refused(): void
    {
        // WordPress would put the body through `http_build_query()` as a query and fail; EmDash's fetch refuses it too.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A GET sends no body');

        try {
            $this->http()->request('GET', 'https://s3.example.com/', [], '{"a":1}', $this->in(10.0), $this->in(10.0), static fn (): bool => true, static fn (): bool => true);
        } finally {
            self::assertSame([], $this->server->requests);
        }
    }

    /**
     * A deadline `$seconds` from now on the fake clock.
     */
    private function in(float $seconds): float
    {
        return $this->clock->now + $seconds;
    }

    private function http(): GuardedHttp
    {
        return new GuardedHttp(
            new UrlGuard(false, fn (string $host): array => $this->hosts[$host] ?? [self::PUBLIC_IP]),
            $this->server,
        );
    }

    private function refusal(string $method, string $url): ProviderError
    {
        try {
            $this->http()->request($method, $url, [], 'POST' === $method ? '{}' : null, $this->in(10.0), $this->in(10.0), static fn (): bool => true, static fn (): bool => true);
        } catch (ProviderError $e) {
            return $e;
        }
        self::fail('The request should have been refused: ' . $url);
    }
}
