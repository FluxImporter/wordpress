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
 */
final class ProviderError extends RuntimeException
{
    /**
     * @param int|null                                  $responseStatus The status a server answered (HTTP_ERROR).
     * @param array{code: string, message: string}|null $remote        The `{error: {code, message}}` it sent.
     * @param array<string, string>|null                $pin           Config values to keep (`FetchRunner`).
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 503,
        public readonly ?int $responseStatus = null,
        public readonly ?array $remote = null,
        public readonly ?array $pin = null
    ) {
        parent::__construct($message);
    }

    public static function blocked(string $message): self
    {
        return new self('URL_BLOCKED', $message, 400);
    }

    public static function badConfig(string $message): self
    {
        return new self('BAD_CONFIG', $message, 400);
    }

    public static function fetchFailed(string $message): self
    {
        return new self('FETCH_FAILED', $message);
    }

    public static function tooLarge(int $limit): self
    {
        return new self('TOO_LARGE', sprintf('The response is larger than the limit of %d bytes', $limit), 413);
    }
}
