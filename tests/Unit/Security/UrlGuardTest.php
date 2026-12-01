<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\CurlTransport;
use FluxImporter\Sources\Url\TransportResult;
use FluxImporter\Tests\Support\FakeResponse;
use FluxImporter\Tests\Support\LocalHttpServer;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SSRF guard (spec U8-U11; EmDash `sources/net.ts`).
 */
final class UrlGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refused(): array
    {
        return [
            'loopback'                  => ['http://127.0.0.1/'],
            'loopback elsewhere in /8'  => ['http://127.5.6.7:8080/feed'],
            'private 10/8'              => ['http://10.1.2.3/'],
            'private 172.16/12'         => ['http://172.20.0.1/'],
            'private 192.168/16'        => ['http://192.168.1.1/'],
            'shared 100.64/10'          => ['http://100.100.100.200/latest/meta-data'],
            'link-local metadata'       => ['http://169.254.169.254/latest/meta-data/'],
            'this network'              => ['http://0.0.0.0/'],
            'multicast'                 => ['http://224.0.0.1/'],
            'decimal IPv4'              => ['http://2130706433/'],
            'hex IPv4'                  => ['http://0x7f.1/'],
            'octal IPv4'                => ['http://0177.0.0.1/'],
            'short IPv4'                => ['http://127.1/'],
            'IPv6 loopback'             => ['http://[::1]/'],
            'IPv6 unspecified'          => ['http://[::]/'],
            'IPv6 link-local'           => ['http://[fe80::1]/'],
            'IPv6 unique local'         => ['http://[fd00:ec2::254]/'],
            'IPv4-mapped IPv6'          => ['http://[::ffff:127.0.0.1]/'],
            'IPv4-mapped IPv6 in hex'   => ['http://[::ffff:7f00:1]/'],
            'IPv4-mapped metadata'      => ['http://[::ffff:a9fe:a9fe]/'],
            'NAT64 metadata'            => ['http://[64:ff9b::a9fe:a9fe]/'],
            '6to4'                      => ['http://[2002:7f00:1::]/'],
            'localhost'                 => ['http://localhost/'],
            'localhost with a dot'      => ['http://localhost./'],
            'a .localhost name'         => ['http://app.localhost/'],
            'a .local name'             => ['http://printer.local/'],
            'a .internal name'          => ['http://db.internal/'],
            'Google metadata'           => ['http://metadata.google.internal/computeMetadata/v1/'],
            'instance-data'             => ['http://instance-data/latest/'],
            'a name resolving inside'   => ['https://intranet.example.com/'],
            'a name with one bad answer' => ['https://mixed.example.com/'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refuses_private_loopback_link_local_metadata_in_production(string $url): void
    {
        $guard = new UrlGuard(false, static fn (string $host): array => match ($host) {
            'intranet.example.com' => ['10.0.0.5'],
            'mixed.example.com'    => ['93.184.216.34', '192.168.0.10'],
            default                => ['93.184.216.34'],
        });

        try {
            $guard->check($url);
            self::fail($url . ' was allowed');
        } catch (ProviderError $e) {
            self::assertSame('URL_BLOCKED', $e->errorCode);
            self::assertSame(400, $e->httpStatus);
        }
    }

    public function test_allows_a_public_name_and_pins_its_address(): void
    {
        $guard = new UrlGuard(false, static fn (): array => ['93.184.216.34', '2606:2800:220:1::248']);

        $resolved = $guard->check('HTTPS://Feeds.Example.COM./a b?q=1#top');

        self::assertSame('https://feeds.example.com/a%20b?q=1', $resolved->url);
        self::assertSame('feeds.example.com', $resolved->host);
        self::assertSame('93.184.216.34', $resolved->ip);
        self::assertSame(443, $resolved->port);
        self::assertSame('feeds.example.com:443:93.184.216.34', $resolved->curlResolve());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'another scheme'   => ['ftp://files.example.com/a.csv'],
            'a file URL'       => ['file:///etc/passwd'],
            'a user name'      => ['https://user:pass@example.com/'],
            'not a URL'        => ['feeds.example.com/a.csv'],
            'too long'         => ['https://example.com/' . str_repeat('a', 2030)],
            'a bad host'       => ['https://exa%6dple.com/'],
            'a zone id'        => ['http://[fe80::1%25eth0]/'],
            'a bad port'       => ['https://example.com:70000/'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_refuses_urls_it_cannot_fetch(string $url): void
    {
        $guard = new UrlGuard(true, static fn (): array => ['93.184.216.34']);

        $this->expectException(ProviderError::class);
        $guard->check($url);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function environments(): array
    {
        return [
            'local'       => ['local', true],
            'development' => ['development', true],
            'staging'     => ['staging', false],
            'production'  => ['production', false],
        ];
    }

    #[DataProvider('environments')]
    public function test_allows_them_in_local_environment(string $environment, bool $allowed): void
    {
        $GLOBALS['wp_test_environment_type'] = $environment;
        $guard = UrlGuard::forSite(static fn (string $host): array => 'localhost' === $host ? ['127.0.0.1'] : []);

        self::assertSame($allowed, $guard->allowsPrivateNetwork());
        foreach (['http://127.0.0.1:8080/feed.csv', 'http://localhost/feed.csv', 'http://[::1]/'] as $url) {
            try {
                $resolved = $guard->check($url);
                self::assertTrue($allowed, $url . ' was allowed in ' . $environment);
                self::assertContains($resolved->ip, ['127.0.0.1', '::1']);
            } catch (ProviderError $e) {
                self::assertFalse($allowed, $url . ' was refused in ' . $environment);
                self::assertSame('URL_BLOCKED', $e->errorCode);
            }
        }
    }

    public function test_dns_rebinding_refused(): void
    {
        // The name answers a public address when checked and a private one afterwards.
        $answers = [['93.184.216.34'], ['127.0.0.1']];
        $calls = 0;
        $guard = new UrlGuard(false, static function () use (&$answers, &$calls): array {
            return $answers[min($calls++, 1)];
        });

        $resolved = $guard->check('https://rebind.example.com/feed');

        self::assertSame(1, $calls, 'the name is resolved once per check');
        self::assertSame('93.184.216.34', $resolved->ip);
        self::assertSame('rebind.example.com:443:93.184.216.34', $resolved->curlResolve());
        $again = null;
        try {
            $again = $guard->check('https://rebind.example.com/feed');
        } catch (ProviderError $e) {
            self::assertSame('URL_BLOCKED', $e->errorCode);
        }
        self::assertNull($again, 'a later private answer is refused');

        // cURL connects to the pinned address and never asks DNS: `rebind.invalid` resolves nowhere, yet the request
        // reaches the local server the guard pinned it to.
        $server = LocalHttpServer::start("pinned\n");
        try {
            $local = new UrlGuard(true, static fn (): array => ['127.0.0.1']);
            $target = $local->check(sprintf('http://rebind.invalid:%d/feed.csv', $server->port));
            $body = '';
            $status = 0;
            $result = (new CurlTransport())->get(
                $target,
                [],
                microtime(true) + 10,
                microtime(true) + 10,
                static function (int $s) use (&$status): bool {
                    $status = $s;
                    return true;
                },
                static function (string $chunk) use (&$body): bool {
                    $body .= $chunk;
                    return true;
                },
            );
            self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
            self::assertSame(200, $status);
            self::assertSame("pinned\n", $body);
        } finally {
            $server->stop();
        }
    }

    public function test_each_redirect_rechecked(): void
    {
        $h = new SourcesHarness();
        try {
            $h->hosts['inside.example.com'] = ['10.9.8.7'];
            $h->server->on('https://feeds.example.com/a', new FakeResponse(302, ['Location' => 'https://feeds.example.com/b']));
            $h->server->on('https://feeds.example.com/b', new FakeResponse(301, ['Location' => 'http://127.0.0.1/admin']));
            $h->server->on('https://feeds.example.com/c', new FakeResponse(302, ['Location' => 'https://inside.example.com/x']));
            $h->server->on('https://feeds.example.com/d', new FakeResponse(302, ['Location' => 'gopher://feeds.example.com/']));

            foreach (['a' => 2, 'c' => 1, 'd' => 1] as $start => $requests) {
                $before = count($h->server->requests);
                $calls = $h->resolverCalls;
                $id = $h->source('https://feeds.example.com/' . $start, null, 'Feed ' . $start);
                try {
                    $h->runner->run($id);
                    self::fail('The redirect from ' . $start . ' was followed');
                } catch (ProviderError $e) {
                    self::assertSame('URL_BLOCKED', $e->errorCode, $start);
                }
                self::assertCount($before + $requests, $h->server->requests, 'no request reaches a refused hop');
                self::assertGreaterThanOrEqual($requests, $h->resolverCalls - $calls, 'every hop is resolved');
                self::assertSame('URL_BLOCKED', $h->row($id)['lastError']['code'] ?? null);
            }
            foreach ($h->server->requests as $request) {
                self::assertSame(SourcesHarness::PUBLIC_IP, $request['ip']);
            }
        } finally {
            $h->cleanup();
        }
    }
}
