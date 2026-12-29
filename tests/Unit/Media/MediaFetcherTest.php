<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\MediaError;
use FluxImporter\Media\MediaFetcher;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Tests\Support\DownloadServer;
use PHPUnit\Framework\TestCase;

/**
 * `Media\MediaFetcher` with a source's `Authorization` header (template-format.md §12.3, Wave 7): it is sent while
 * each hop's origin is the first URL's and dropped for good at the first hop to another; a refused download says which
 * origin refused it; and no header value reaches a log or a message.
 */
final class MediaFetcherTest extends TestCase
{
    private const HEADER = 'Bearer test-download-token-fetcher';

    private float $now = 1_798_545_600.0;

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function test_sends_authorization_to_the_first_origin_and_through_same_origin_redirects(): void
    {
        $server = new DownloadServer([
            ['url' => 'https://pim.example.com/media/1/download', 'status' => 302, 'location' => 'https://PIM.example.com:443/files/1.jpg'],
            ['url' => 'https://pim.example.com/files/1.jpg', 'status' => 200],
        ]);

        $got = $this->fetch($server, 'https://pim.example.com/media/1/download', self::HEADER);

        self::assertSame(200, $got['status']);
        self::assertSame([self::HEADER, self::HEADER], array_column($server->requests, 'authorization'));
    }

    public function test_drops_authorization_at_the_first_hop_to_another_origin_and_never_adds_it_back(): void
    {
        $server = new DownloadServer([
            ['url' => 'https://pim.example.com/media/1/download', 'status' => 302, 'location' => 'https://cdn.example.net/hop/1'],
            ['url' => 'https://cdn.example.net/hop/1', 'status' => 302, 'location' => 'https://pim.example.com/files/1.jpg'],
            ['url' => 'https://pim.example.com/files/1.jpg', 'status' => 200],
        ]);

        $this->fetch($server, 'https://pim.example.com/media/1/download', self::HEADER);

        self::assertSame([self::HEADER, null, null], array_column($server->requests, 'authorization'));
    }

    public function test_another_port_or_a_downgrade_to_http_is_another_origin(): void
    {
        foreach (['https://pim.example.com:8443/files/1.jpg', 'http://pim.example.com/files/1.jpg'] as $location) {
            $server = new DownloadServer([
                ['url' => 'https://pim.example.com/media/1', 'status' => 302, 'location' => $location],
                ['url' => $location, 'status' => 200],
            ]);

            $this->fetch($server, 'https://pim.example.com/media/1', self::HEADER);

            self::assertSame([self::HEADER, null], array_column($server->requests, 'authorization'), $location);
        }
    }

    public function test_without_a_header_none_is_sent(): void
    {
        $server = new DownloadServer([['url' => 'https://pim.example.com/media/1.jpg', 'status' => 200]]);

        $this->fetch($server, 'https://pim.example.com/media/1.jpg');

        self::assertSame([null], array_column($server->requests, 'authorization'));
        self::assertArrayNotHasKey('Authorization', $server->requests[0]['headers']);
    }

    public function test_a_refusal_names_the_origin_of_the_hop_that_refused(): void
    {
        $server = new DownloadServer([
            ['url' => 'https://pim.example.com/media/1/download', 'status' => 302, 'location' => 'https://cdn.example.net:8443/signed/1.jpg'],
            ['url' => 'https://cdn.example.net:8443/signed/1.jpg', 'status' => 401],
        ]);

        try {
            $this->fetch($server, 'https://pim.example.com/media/1/download', self::HEADER);
            self::fail('The download should have been refused');
        } catch (MediaError $e) {
            self::assertSame([401, 'https://cdn.example.net:8443'], [$e->httpStatus, $e->origin]);
        }

        $same = new DownloadServer([['url' => 'https://pim.example.com/media/2.jpg', 'status' => 403]]);
        try {
            $this->fetch($same, 'https://pim.example.com/media/2.jpg', self::HEADER);
            self::fail('The download should have been refused');
        } catch (MediaError $e) {
            self::assertSame([403, 'https://pim.example.com'], [$e->httpStatus, $e->origin]);
        }
    }

    public function test_media_fetcher_never_logs_a_header(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'flux-test-log-');
        $this->files[] = $log;
        $previous = ini_set('error_log', $log);
        $messages = [];
        try {
            $cases = [
                [['url' => 'https://pim.example.com/a.jpg', 'status' => 200]],
                [['url' => 'https://pim.example.com/b.jpg', 'status' => 401]],
                [['url' => 'https://pim.example.com/c.jpg', 'status' => 302, 'location' => 'https://cdn.example.net/c.jpg'],
                    ['url' => 'https://cdn.example.net/c.jpg', 'status' => 500]],
                // A response no case lists: the transport fails, and the fetcher says why.
                [],
            ];
            foreach ($cases as $i => $responses) {
                $url = [] === $responses ? 'https://pim.example.com/d.jpg' : $responses[0]['url'];
                try {
                    $this->fetch(new DownloadServer($responses), $url, self::HEADER);
                } catch (MediaError $e) {
                    $messages[] = $e->getMessage() . ' ' . (string) json_encode($e->issue());
                }
            }
        } finally {
            ini_set('error_log', false === $previous ? '' : $previous);
        }

        self::assertCount(3, $messages);
        self::assertStringNotContainsString('test-download-token', (string) file_get_contents($log));
        foreach ($messages as $message) {
            self::assertStringNotContainsString('test-download-token', $message);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(DownloadServer $server, string $url, ?string $authorization = null): array
    {
        $guard = new UrlGuard(false, static fn (string $host): array => ['93.184.216.34']);
        $fetcher = new MediaFetcher($guard, $server, fn (): float => $this->now);
        $got = $fetcher->fetch($url, 'image', 1_000_000, $this->now + 30.0, null, null, $authorization);
        if (isset($got['path'])) {
            $this->files[] = $got['path'];
        }

        return $got;
    }

    public function test_the_header_argument_is_marked_sensitive_so_a_stack_trace_hides_it(): void
    {
        $param = array_values(array_filter(
            (new \ReflectionMethod(MediaFetcher::class, 'fetch'))->getParameters(),
            static fn (\ReflectionParameter $p): bool => 'authorization' === $p->getName(),
        ))[0];

        self::assertSame(['SensitiveParameter'], array_map(
            static fn (\ReflectionAttribute $a): string => $a->getName(),
            $param->getAttributes(),
        ));
    }
}
