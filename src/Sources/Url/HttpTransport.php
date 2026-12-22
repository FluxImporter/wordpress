<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use FluxImporter\Security\ResolvedUrl;

/**
 * One HTTP GET to an address the guard pinned, with no redirect followed (spec U10, U12). An add-on may implement it
 * (a test double, a site's own transport), so it keeps this one method; `RequestTransport` adds a method and body.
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
}
