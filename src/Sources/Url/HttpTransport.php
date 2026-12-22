<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use FluxImporter\Security\ResolvedUrl;

/**
 * One HTTP exchange with an address the guard pinned, with no redirect followed (spec U10, U12): a GET for the URL
 * source and media, or a GET or POST for an extension through `GuardedHttp` (connectors.md §4.2).
 */
interface HttpTransport
{
    /**
     * Sends `$headers` to `$target->url`, connecting to `$target->ip` only. `$onHead` gets the final response's status
     * and headers (names lower-cased, repeated ones joined by ", ") once they are complete, and answers whether to read
     * the body; `$onBody` gets each piece of it and answers whether to go on. Deadlines are absolute, in
     * `microtime(true)` seconds.
     *
     * @param array<string, string>                     $headers
     * @param Closure(int, array<string, string>): bool $onHead
     * @param Closure(string): bool                     $onBody
     */
    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult;

    /**
     * As `get()`, with `$method` (`GET` or `POST`) and `$body`, sent as given (null sends none).
     *
     * @param array<string, string>                     $headers
     * @param Closure(int, array<string, string>): bool $onHead
     * @param Closure(string): bool                     $onBody
     */
    public function request(
        string $method,
        ResolvedUrl $target,
        array $headers,
        ?string $body,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult;
}
