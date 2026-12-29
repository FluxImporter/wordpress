<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

use RuntimeException;

/**
 * A fetch's expected failure (EmDash `ProviderError`, `sources/provider.ts:151-171`; `UrlSourceError`, `net.ts:36-47`).
 * Its code and message are saved as the source's `lastError` and answered with `httpStatus`. The message never
 * quotes a secret. `pin`: values to keep in the source's config even though the fetch failed, such as an SFTP host key
 * from a key exchange that succeeded before the login failed (`FetchRunner`, EmDash `ProviderError.pin`).
 *
 * The default status is 503, not EmDash's 502: Cloudflare replaces a 502 with its own page (spec U20, Ruling 28).
 *
 * `retryAt` (`waiting()`): another request is refreshing an OAuth credential this fetch needs (connectors.md §10.5).
 * `FetchRunner` ends the step with that time instead of failing; a picker route answers the 503 as it is.
 *
 * `tooLate` (`tooLate()`): an OAuth token source refused to start a refresh because its deadline leaves too little time
 * for one (`OAuthTokenSource`). A media download's header call defers its record on it, as on `waiting()`, instead of
 * caching the failure (template-format.md §12.3).
 */
final class ProviderError extends RuntimeException
{
    /**
     * @param int|null                                  $responseStatus The status a server answered (HTTP_ERROR).
     * @param array{code: string, message: string}|null $remote        The `{error: {code, message}}` it sent.
     * @param array<string, string>|null                $pin           Config values to keep (`FetchRunner`).
     * @param float|null                                $retryAt       When to try again (`waiting()`), in seconds.
     * @param bool                                      $tooLate       Too little time was left to refresh a token
     *                                                                 (`tooLate()`).
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 503,
        public readonly ?int $responseStatus = null,
        public readonly ?array $remote = null,
        public readonly ?array $pin = null,
        public readonly ?float $retryAt = null,
        public readonly bool $tooLate = false
    ) {
        parent::__construct($message);
    }

    public static function blocked(string $message): self
    {
        return new self('URL_BLOCKED', $message, 400);
    }

    /**
     * An OAuth credential used without Flux Importer Pro's protocol (connectors.md §10.1).
     */
    public static function proRequired(): self
    {
        return new self('PRO_REQUIRED', 'OAuth credentials need Flux Importer Pro', 403);
    }

    public static function badConfig(string $message): self
    {
        return new self('BAD_CONFIG', $message, 400);
    }

    public static function fetchFailed(string $message): self
    {
        return new self('FETCH_FAILED', $message);
    }

    /**
     * Another request holds an OAuth credential's refresh lock: try again at `$retryAt` (connectors.md §10.5).
     */
    public static function waiting(float $retryAt): self
    {
        return new self('CONNECT_FAILED', 'Signing in again; try in a moment', 503, null, null, null, $retryAt);
    }

    /**
     * An OAuth token source's deadline leaves less than a token request and the write margin, so it doesn't start a
     * refresh (connectors.md §10.4, template-format.md §12.3). Nothing was sent.
     */
    public static function tooLate(string $credential): self
    {
        return new self(
            'CONNECT_FAILED',
            sprintf('Too little of the fetch\'s time was left to refresh the sign-in for %s; fetch again', $credential),
            tooLate: true,
        );
    }

    public static function tooLarge(int $limit): self
    {
        return new self('TOO_LARGE', sprintf('The response is larger than the limit of %d bytes', $limit), 413);
    }
}
