<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Sources\Url\TransportResult;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Tests\Support\LocalHttpServer;
use PHPUnit\Framework\TestCase;

/**
 * The transport through the WordPress HTTP API against PHP's built-in server (spec U10, U12): what it hands over, how
 * each deadline ends an exchange, the address it is pinned to, and that its hooks touch no other request.
 */
final class WpHttpTransportTest extends TestCase
{
    private ?LocalHttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        putenv('http_proxy');
        putenv('HTTP_PROXY');
    }

    public function test_hands_over_the_head_and_the_body(): void
    {
        $this->server = LocalHttpServer::start("a,b\n1,2\n", ['ETag' => '"v1"', 'X-Twice' => 'one']);
        $status = 0;
        $head = [];
        $body = '';

        $result = $this->get(
            ['X-Api-Key' => 'k3y'],
            10.0,
            10.0,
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

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertSame(200, $status);
        self::assertSame('"v1"', $head['etag'] ?? null);
        self::assertArrayNotHasKey('content-encoding', $head);
        self::assertSame("a,b\n1,2\n", $body);
    }

    public function test_a_head_it_refuses_stops_before_the_body(): void
    {
        $this->server = LocalHttpServer::start(str_repeat('x', 1000));
        $bodyCalls = 0;

        $result = $this->get([], 10.0, 10.0, static fn (): bool => false, static function () use (&$bodyCalls): bool {
            $bodyCalls++;
            return true;
        });

        self::assertSame(TransportResult::STOPPED, $result->outcome);
        self::assertSame(0, $bodyCalls);
    }

    public function test_no_head_before_its_deadline_is_a_headers_timeout(): void
    {
        $this->server = LocalHttpServer::start('late', [], 3000);
        $started = microtime(true);

        $result = $this->get([], 1.0, 10.0, static fn (): bool => true, static fn (): bool => true);

        self::assertSame(TransportResult::HEADERS_TIMEOUT, $result->outcome);
        self::assertLessThan(2.9, microtime(true) - $started);
    }

    public function test_a_body_past_the_deadline_stops_there(): void
    {
        $this->server = LocalHttpServer::start(str_repeat('y', 200), [], 0, 25);
        $received = 0;

        $result = $this->get([], 5.0, 1.5, static fn (): bool => true, static function (string $c) use (&$received): bool {
            $received += strlen($c);
            return true;
        });

        self::assertSame(TransportResult::DEADLINE, $result->outcome);
        self::assertGreaterThan(0, $received);
        self::assertLessThan(200, $received);
    }

    public function test_a_line_break_in_a_header_name_cannot_add_a_header(): void
    {
        // The feed answers 200 only to a request that carries X-Injected: yes.
        $this->server = LocalHttpServer::start('secret', [], 0, 0, ['X-Injected', 'yes']);
        $status = 0;

        $result = $this->get(
            ["X-Pad: 1\r\nX-Injected" => 'yes'],
            5.0,
            5.0,
            static function (int $s) use (&$status): bool {
                $status = $s;
                return true;
            },
            static fn (): bool => true,
        );

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertSame(401, $status, 'the line break in the name started a new header');
    }

    public function test_a_refused_connection_fails(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $target = new ResolvedUrl(sprintf('http://127.0.0.1:%d/', $port), '127.0.0.1', '127.0.0.1', $port, 'http');

        $result = (new WpHttpTransport())->get(
            $target,
            [],
            microtime(true) + 5,
            microtime(true) + 5,
            static fn (): bool => true,
            static fn (): bool => true,
        );

        self::assertSame(TransportResult::FAILED, $result->outcome);
        self::assertNotSame('', $result->error);
    }

    public function test_a_proxy_from_the_environment_is_not_used(): void
    {
        $this->server = LocalHttpServer::start('direct');
        putenv('http_proxy=http://127.0.0.1:9');
        putenv('HTTP_PROXY=http://127.0.0.1:9');
        $body = '';

        $result = $this->get([], 5.0, 5.0, static fn (): bool => true, static function (string $c) use (&$body): bool {
            $body .= $c;
            return true;
        });

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertSame('direct', $body);
    }

    public function test_the_pinned_address_is_used_without_asking_dns(): void
    {
        // `feed.invalid` resolves nowhere, yet the request reaches the local server it is pinned to.
        $this->server = LocalHttpServer::start("pinned\n");
        $body = '';

        $result = $this->get([], 5.0, 5.0, static fn (): bool => true, static function (string $c) use (&$body): bool {
            $body .= $c;
            return true;
        });

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertSame("pinned\n", $body);
    }

    public function test_the_request_goes_through_the_wordpress_http_api(): void
    {
        $this->server = LocalHttpServer::start('real');
        $seen = [];
        $spy = static function ($pre, array $args, string $url) use (&$seen) {
            $seen[] = [$url, $args['redirection'], $args['user-agent']];
            return $pre;
        };
        add_filter('pre_http_request', $spy, 10, 3);
        try {
            $result = $this->get([], 5.0, 5.0, static fn (): bool => true, static fn (): bool => true);
        } finally {
            remove_filter('pre_http_request', $spy, 10);
        }

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertCount(1, $seen);
        self::assertSame(0, $seen[0][1], 'redirects are left to the caller, which checks each hop');
        self::assertStringStartsWith('FluxImporter/', $seen[0][2]);
    }

    public function test_an_answer_a_filter_gives_is_handed_over(): void
    {
        $answer = static fn (): array => [
            'headers'  => ['ETag' => '"f"'],
            'body'     => 'from a filter',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies'  => [],
            'filename' => null,
        ];
        add_filter('pre_http_request', $answer);
        $status = 0;
        $head = [];
        $body = '';
        try {
            $target = new ResolvedUrl('http://feed.invalid/x', 'feed.invalid', '127.0.0.1', 80, 'http');
            $result = (new WpHttpTransport())->get(
                $target,
                [],
                microtime(true) + 5,
                microtime(true) + 5,
                static function (int $s, array $h) use (&$status, &$head): bool {
                    $status = $s;
                    $head = $h;
                    return true;
                },
                static function (string $c) use (&$body): bool {
                    $body .= $c;
                    return true;
                },
            );
        } finally {
            remove_filter('pre_http_request', $answer);
        }

        self::assertSame(TransportResult::COMPLETE, $result->outcome, $result->error);
        self::assertSame([200, '"f"', 'from a filter'], [$status, $head['etag'] ?? null, $body]);
    }

    public function test_its_hooks_are_gone_after_the_request(): void
    {
        $this->server = LocalHttpServer::start('once');
        $before = [has_action('http_api_curl'), has_action('requests-requests.before_request')];

        $this->get([], 5.0, 5.0, static fn (): bool => true, static fn (): bool => true);

        self::assertSame($before, [has_action('http_api_curl'), has_action('requests-requests.before_request')]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(array $headers, float $headersIn, float $deadlineIn, \Closure $onHead, \Closure $onBody): TransportResult
    {
        $port = (int) $this->server?->port;
        // A name no DNS knows, pinned to the local server.
        $target = new ResolvedUrl(sprintf('http://feed.invalid:%d/x', $port), 'feed.invalid', '127.0.0.1', $port, 'http');
        $now = microtime(true);

        return (new WpHttpTransport())->get($target, $headers, $now + $headersIn, $now + $deadlineIn, $onHead, $onBody);
    }
}
