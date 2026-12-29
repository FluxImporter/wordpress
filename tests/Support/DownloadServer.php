<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Sources\Url\HttpTransport;
use FluxImporter\Sources\Url\TransportResult;

/**
 * An HTTP transport that answers `download-auth/cases.json`'s `responses` in order (template-format.md §12.3): each
 * request must be for the next response's `url`, a `3xx` carries `location`, a `200` without `body` sends a small PNG,
 * and `elapsedMs` moves the test's clocks (`$elapse`) while the request runs. It records each request's URL, its
 * `Authorization` header (null for none) and all its headers.
 */
final class DownloadServer implements HttpTransport
{
    /** @var list<array{url: string, authorization: ?string, headers: array<string, string>}> */
    public array $requests = [];

    /** @var list<string> What went wrong: a request no response was listed for. */
    public array $unexpected = [];

    /**
     * @param list<array{url: string, status: int, location?: string, body?: string, elapsedMs?: int}> $responses
     * @param (Closure(float): void)|null                                                           $elapse
     */
    public function __construct(private array $responses, private readonly ?Closure $elapse = null)
    {
    }

    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        $authorization = null;
        foreach ($headers as $name => $value) {
            if ('authorization' === strtolower((string) $name)) {
                $authorization = (string) $value;
            }
        }
        $this->requests[] = ['url' => $target->url, 'authorization' => $authorization, 'headers' => $headers];
        $response = array_shift($this->responses);
        if (null === $response || $response['url'] !== $target->url) {
            $this->unexpected[] = $target->url;
            return new TransportResult(TransportResult::FAILED, 'no response was listed for ' . $target->url);
        }
        if (isset($response['elapsedMs']) && null !== $this->elapse) {
            ($this->elapse)($response['elapsedMs'] / 1000);
        }
        $status = $response['status'];
        $body = $response['body'] ?? (200 === $status ? MediaServer::png(20, 120, 220) : '');
        $head = ['content-length' => (string) strlen($body)];
        if (200 === $status && ! isset($response['body'])) {
            $head['content-type'] = 'image/png';
        }
        if (isset($response['location'])) {
            $head['location'] = $response['location'];
        }
        if (! $onHead($status, $head)) {
            return new TransportResult(TransportResult::STOPPED);
        }
        if ('' !== $body && ! $onBody($body)) {
            return new TransportResult(TransportResult::STOPPED);
        }

        return new TransportResult(TransportResult::COMPLETE);
    }

    /**
     * Whether every listed response was asked for.
     */
    public function done(): bool
    {
        return [] === $this->responses;
    }
}
