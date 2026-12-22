<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use FluxImporter\Security\ResolvedUrl;

/**
 * A transport that also sends a POST with a body, for extensions through `GuardedHttp` (connectors.md §4.2). It
 * extends `HttpTransport` rather than changing it, so a class that implements only `get()` keeps loading.
 */
interface RequestTransport extends HttpTransport
{
    /**
     * As `get()`, with `$method` and `$body`, sent as given (null sends none). The caller sends only GET or POST, and
     * a body only with POST (`GuardedHttp` checks both).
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
