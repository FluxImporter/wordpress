<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Url;

use Closure;
use FluxImporter\Security\UrlGuard;
use InvalidArgumentException;

/**
 * HTTP for an extension's hosts that the user types, such as Pro's S3 endpoint and GraphQL URL (connectors.md §4.2
 * and D15; EmDash `ProviderContext.fetch` and `createExtensionFetch()`). It makes the URL source's checks, so the two
 * can't drift: `http` or `https` only, no user name or password, at most 2,048 characters, no blocked name
 * (`localhost`, `metadata.google.internal`, `*.internal` and the rest), and every address the name resolves to
 * public, unless the site allows private networks (`UrlGuard::forSite()`: a `local` or `development` site). The
 * request goes to the address checked and nowhere else (`CURLOPT_RESOLVE`, through `WpHttpTransport`).
 *
 * No redirect is followed: a `3xx` reaches `$onHead` as it is, with its `Location`, and the caller decides what it
 * means (S3's `301 PermanentRedirect` names the bucket's region). The body is never buffered: it reaches `$onBody`
 * as it arrives, so an S3 object streams to the staged file. Nor is it capped here: `$onBody` counts the bytes against
 * the site's limit and returns false past it (connectors.md §5: S3's downloaded bytes, GraphQL's received bytes).
 *
 * Nothing in the free plugin calls it. It is an extension point that does nothing until Flux Importer Pro uses it.
 */
final class GuardedHttp
{
    public const METHODS = ['GET', 'POST'];

    public function __construct(private readonly UrlGuard $guard, private readonly RequestTransport $transport)
    {
    }

    /**
     * The site's guarded HTTP: its URL guard and the WordPress HTTP API.
     */
    public static function forSite(): self
    {
        return new self(UrlGuard::forSite(), new WpHttpTransport());
    }

    /**
     * Checks `$url`, then sends one request to the address it resolved to. `$onHead` gets the status and headers
     * (names lower-cased, repeated ones joined by ", ") and answers whether to read the body; `$onBody` gets each
     * piece of it and answers whether to go on. Deadlines are absolute, in `microtime(true)` seconds: the response
     * headers by `$headersDeadline`, the whole exchange by `$deadline`.
     *
     * The guard's `ProviderError` reaches the caller, and nothing is sent: `URL_BLOCKED` for a URL or address it
     * refuses, `FETCH_FAILED` for a name that doesn't resolve.
     *
     * @param  array<string, string>                     $headers
     * @param  Closure(int, array<string, string>): bool $onHead
     * @param  Closure(string): bool                     $onBody
     * @throws InvalidArgumentException For a method other than GET or POST, or a GET with a body.
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        $method = strtoupper($method);
        if (! in_array($method, self::METHODS, true)) {
            throw new InvalidArgumentException(sprintf('GuardedHttp sends GET or POST, not %s', $method));
        }
        if ('GET' === $method && null !== $body) {
            throw new InvalidArgumentException('A GET sends no body');
        }
        $target = $this->guard->check($url);

        return $this->transport->request(
            $method,
            $target,
            $headers,
            $body,
            $headersDeadline,
            $deadline,
            $onHead,
            $onBody,
        );
    }
}
