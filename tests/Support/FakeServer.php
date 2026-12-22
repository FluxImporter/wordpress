<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Sources\Url\RequestTransport;
use FluxImporter\Sources\Url\TransportResult;

/**
 * An HTTP transport that answers from scripts instead of the network, on a `FakeClock`. It records every request, the
 * address it was pinned to, and how many body bytes it handed over.
 */
final class FakeServer implements RequestTransport
{
    /**
     * @var list<array{method: string, url: string, host: string, ip: string, port: int, headers: array<string, string>,
     *     body: string|null}>
     */
    public array $requests = [];

    public int $bodyBytesSent = 0;

    /** @var array<string, FakeResponse|Closure(array<string, string>): FakeResponse> */
    private array $routes = [];

    public function __construct(private readonly FakeClock $clock)
    {
    }

    /**
     * @param FakeResponse|Closure(array<string, string>): FakeResponse $answer Gets the request's headers, lower-cased.
     */
    public function on(string $url, FakeResponse|Closure $answer): void
    {
        $this->routes[$url] = $answer;
    }

    /**
     * Serves `$file` at `$url` with Relay's validators, conditional requests and ranges.
     */
    public function serveFile(string $url, FakeFile $file): FakeFile
    {
        $this->on($url, static function (array $request) use ($file): FakeResponse {
            $etag = null === $file->etag ? null : '"' . $file->etag . '"';
            $common = array_filter([
                'Content-Type'  => $file->contentType,
                'ETag'          => $etag,
                'Last-Modified' => $file->lastModified,
                'Accept-Ranges' => $file->ranges ? 'bytes' : null,
            ], static fn (?string $v): bool => null !== $v);
            if ($file->conditional) {
                $match = null !== $etag && ($request['if-none-match'] ?? null) === $etag;
                $since = null === $etag && null !== $file->lastModified
                    && ($request['if-modified-since'] ?? null) === $file->lastModified;
                if ($match || $since) {
                    return new FakeResponse(304, $common);
                }
            }
            $total = strlen($file->body);
            $range = $request['range'] ?? '';
            $ifRange = $request['if-range'] ?? null;
            if ($file->ranges && 1 === preg_match('/^bytes=(\d+)-$/', $range, $m) && (null === $ifRange || $ifRange === $etag)) {
                $start = (int) $m[1];
                if ($start >= $total) {
                    return new FakeResponse(416, ['Content-Range' => 'bytes */' . $total]);
                }
                return new FakeResponse(206, $common + [
                    'Content-Range'  => sprintf('bytes %d-%d/%d', $start, $total - 1, $total),
                    'Content-Length' => (string) ($total - $start),
                ], substr($file->body, $start), $file->bytesPerSecond);
            }
            $headers = $file->length ? $common + ['Content-Length' => (string) $total] : $common;
            return new FakeResponse(200, $headers, $file->body, $file->bytesPerSecond);
        });

        return $file;
    }

    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        return $this->request('GET', $target, $headers, null, $headersDeadline, $deadline, $onHead, $onBody);
    }

    public function request(
        string $method,
        ResolvedUrl $target,
        array $headers,
        ?string $body,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        $this->requests[] = [
            'method'  => $method,
            'url'     => $target->url,
            'host'    => $target->host,
            'ip'      => $target->ip,
            'port'    => $target->port,
            'headers' => $lower,
            'body'    => $body,
        ];
        $answer = $this->routes[$target->url] ?? new FakeResponse(404, ['Content-Type' => 'text/plain'], 'Not found');
        $response = $answer instanceof Closure ? $answer($lower) : $answer;

        $this->clock->advance($response->headersAfter);
        if ($this->clock->now > $headersDeadline) {
            // A real transport gives up at the deadline, not after it.
            $this->clock->now = $headersDeadline;
            return new TransportResult(TransportResult::HEADERS_TIMEOUT);
        }
        $head = [];
        foreach ($response->headers as $name => $value) {
            $head[strtolower($name)] = $value;
        }
        if (! $onHead($response->status, $head)) {
            return new TransportResult(TransportResult::STOPPED);
        }
        $sent = 0;
        foreach (str_split($response->body, 64) as $chunk) {
            if ('' === $chunk) {
                break;
            }
            if (null !== $response->failAfter && $sent + strlen($chunk) > $response->failAfter) {
                $part = substr($chunk, 0, max(0, $response->failAfter - $sent));
                if ('' !== $part && $onBody($part)) {
                    $this->bodyBytesSent += strlen($part);
                }
                return new TransportResult(TransportResult::FAILED, sprintf(
                    'transfer closed with %d bytes remaining to read',
                    strlen($response->body) - $response->failAfter,
                ));
            }
            if (null !== $response->bytesPerSecond) {
                $this->clock->advance(strlen($chunk) / $response->bytesPerSecond);
                if ($this->clock->now > $deadline) {
                    $this->clock->now = $deadline;
                    return new TransportResult(TransportResult::DEADLINE);
                }
            }
            if (! $onBody($chunk)) {
                return new TransportResult(TransportResult::STOPPED);
            }
            $sent += strlen($chunk);
            $this->bodyBytesSent += strlen($chunk);
        }

        return new TransportResult(TransportResult::COMPLETE);
    }
}
