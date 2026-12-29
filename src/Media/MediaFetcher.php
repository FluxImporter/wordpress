<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Media;

use Closure;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\HttpTransport;
use FluxImporter\Sources\Url\TransportResult;

/**
 * One guarded download for an `image` or `file` mapping (EmDash's `createMediaFetcher`, `sources/media-fetch.ts`; spec
 * I8): the URL guard checks and pins every hop, at most 5 redirects are followed, the body streams to a temporary file
 * and is cut once it passes the limit. 10 s to the final response's headers, 30 s in all, never past the caller's
 * deadline.
 *
 * The only credential it sends is the `Authorization` header a source's provider supplied (template-format.md §12.3,
 * Wave 7): only while each hop's origin is the first URL's (`ResolvedUrl::origin()`), dropped for good at the first hop
 * to another, as `UrlProvider` drops a URL source's credential header. It never logs a header or puts one in a message.
 *
 * @phpstan-type Fetched array{status: 200, path: string, contentType: ?string, finalUrl: string, etag: ?string,
 *     lastModified: ?string}|array{status: 304}
 */
final class MediaFetcher
{
    public const HEADERS_SECONDS = 10.0;

    public const TOTAL_SECONDS = 30.0;

    private const REDIRECTS = [301, 302, 303, 307, 308];

    private const ACCEPT = ['image' => 'image/*,*/*;q=0.8', 'file' => '*/*'];

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock Unix seconds; `microtime(true)` by default.
     */
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly HttpTransport $transport,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * The checks that need no network (host names, IP literals).
     *
     * @throws MediaError For a host that is not allowed (`media_blocked`).
     */
    public function checkHost(string $url): void
    {
        try {
            $this->guard->checkWithoutDns($url);
        } catch (ProviderError $e) {
            throw new MediaError('media_blocked', $e->getMessage());
        }
    }

    /**
     * Downloads `$url` into a temporary file the caller deletes. A `304` comes back only to a conditional request
     * (`$etag` or `$lastModified`). `$authorization` is sent as `Authorization` to the first URL's origin only; it is
     * `#[\SensitiveParameter]`, so a stack trace through this call never shows it (PHP 8.2 and later).
     *
     * @return Fetched
     * @throws MediaError With `deadline` set when the caller's deadline, not the 30 s limit, cut it short.
     */
    public function fetch(
        string $url,
        string $kind,
        int $maxBytes,
        float $deadline,
        ?string $etag = null,
        ?string $lastModified = null,
        #[\SensitiveParameter] ?string $authorization = null
    ): array {
        $now = ($this->clock)();
        $total = max(0.0, min(self::TOTAL_SECONDS, $deadline - $now));
        $deadlineBound = $deadline - $now < self::TOTAL_SECONDS;
        $until = $now + $total;
        $headersBy = min($until, $now + self::HEADERS_SECONDS);
        $headers = ['Accept' => self::ACCEPT[$kind] ?? '*/*'];
        if (null !== $etag) {
            $headers['If-None-Match'] = $etag;
        }
        if (null !== $lastModified) {
            $headers['If-Modified-Since'] = $lastModified;
        }
        $conditional = null !== $etag || null !== $lastModified;
        $path = (string) tempnam(get_temp_dir(), 'flux-media-');
        $firstOrigin = null;
        try {
            for ($hop = 0;; $hop++) {
                try {
                    $target = $this->guard->check($url);
                } catch (ProviderError $e) {
                    throw new MediaError(
                        'URL_BLOCKED' === $e->errorCode ? 'media_blocked' : 'media_fetch_failed',
                        $e->getMessage(),
                    );
                }
                $firstOrigin ??= $target->origin();
                if (null !== $authorization && $target->origin() !== $firstOrigin) {
                    // Another origin: the header goes no further, not even back to the first origin.
                    $authorization = null;
                }
                $sent = null === $authorization ? $headers : $headers + ['Authorization' => $authorization];
                $r = $this->exchange($target, $sent, $headersBy, $until, $path, $maxBytes, $conditional);
                if ('redirect' === $r->mode) {
                    if (UrlGuard::MAX_REDIRECTS === $hop) {
                        throw new MediaError('media_fetch_failed', sprintf(
                            'More than %d redirects',
                            UrlGuard::MAX_REDIRECTS,
                        ));
                    }
                    $url = (string) MediaUrl::resolve((string) $r->location, $target->url);
                    continue;
                }
                if (null !== $r->error) {
                    throw $r->error;
                }
                $outcome = $r->result instanceof TransportResult ? $r->result->outcome : TransportResult::FAILED;
                if (TransportResult::HEADERS_TIMEOUT === $outcome) {
                    $error = new MediaError('media_fetch_failed', sprintf(
                        'No response within %d s',
                        (int) ceil(min(self::HEADERS_SECONDS, $total)),
                    ));
                    $error->deadline = $deadlineBound && $headersBy >= $until;
                    throw $error;
                }
                if (TransportResult::DEADLINE === $outcome) {
                    $error = new MediaError('media_fetch_failed', sprintf(
                        'The download did not finish within %d s',
                        (int) ceil($total),
                    ));
                    $error->deadline = $deadlineBound;
                    throw $error;
                }
                if (TransportResult::FAILED === $outcome) {
                    $reason = $r->result instanceof TransportResult ? $r->result->error : '';
                    throw new MediaError('media_fetch_failed', 'The download failed' . ('' === $reason ? '' : ': '
                        . $reason));
                }
                if ('unchanged' === $r->mode) {
                    return ['status' => 304];
                }
                if ('error' === $r->mode) {
                    throw new MediaError(
                        'media_http_error',
                        sprintf('The server answered HTTP %d', $r->status),
                        $r->status,
                        DownloadAuthoriser::origin($target->url),
                    );
                }
                if (0 === $r->written) {
                    throw new MediaError('media_fetch_failed', 'The server sent an empty file');
                }
                $done = $path;
                $path = '';
                return [
                    'status' => 200,
                    'path' => $done,
                    'contentType' => $r->headers['content-type'] ?? null,
                    'finalUrl' => $target->url,
                    'etag' => self::text($r->headers['etag'] ?? null),
                    'lastModified' => self::text($r->headers['last-modified'] ?? null),
                ];
            }
        } finally {
            if ('' !== $path && is_file($path)) {
                wp_delete_file($path);
            }
        }
    }

    /**
     * One request: decides on the response's head and streams a 2xx body into `$path`.
     *
     * @param array<string, string> $headers
     */
    private function exchange(
        \FluxImporter\Security\ResolvedUrl $target,
        array $headers,
        float $headersBy,
        float $until,
        string $path,
        int $maxBytes,
        bool $conditional
    ): \stdClass {
        $r = (object) [
            'mode' => null,
            'status' => 0,
            'headers' => [],
            'location' => null,
            'error' => null,
            'handle' => null,
            'written' => 0,
            'result' => null,
        ];
        $onHead = static function (int $status, array $h) use ($r, $path, $maxBytes, $conditional): bool {
            $r->status = $status;
            $r->headers = $h;
            if (in_array($status, self::REDIRECTS, true) && isset($h['location'])) {
                $r->mode = 'redirect';
                $r->location = $h['location'];
                return false;
            }
            if (304 === $status && $conditional) {
                $r->mode = 'unchanged';
                return false;
            }
            if ($status < 200 || $status > 299) {
                $r->mode = 'error';
                return false;
            }
            $encoding = strtolower(trim($h['content-encoding'] ?? ''));
            if ('' !== $encoding && 'identity' !== $encoding) {
                $r->error = new MediaError('media_fetch_failed', sprintf(
                    'The server sent a %s-encoded body, which was not asked for',
                    $encoding,
                ));
                return false;
            }
            $length = $h['content-length'] ?? null;
            if (null !== $length && 1 === preg_match('/^\d+$/', trim($length)) && (int) trim($length) > $maxBytes) {
                $r->error = self::tooLarge($maxBytes);
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
            $handle = fopen($path, 'wb');
            if (false === $handle) {
                $r->error = new MediaError('media_fetch_failed', 'The downloaded file could not be written');
                return false;
            }
            $r->handle = $handle;
            $r->mode = 'body';
            return true;
        };
        $onBody = static function (string $chunk) use ($r, $maxBytes): bool {
            if ('body' !== $r->mode || ! is_resource($r->handle)) {
                return false;
            }
            if ($r->written + strlen($chunk) > $maxBytes) {
                $r->error = self::tooLarge($maxBytes);
                return false;
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite
            if (false === fwrite($r->handle, $chunk)) {
                $r->error = new MediaError('media_fetch_failed', 'The downloaded file could not be written');
                return false;
            }
            $r->written += strlen($chunk);
            return true;
        };
        try {
            $r->result = $this->transport->get($target, $headers, $headersBy, $until, $onHead, $onBody);
        } finally {
            if (is_resource($r->handle)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
                fclose($r->handle);
            }
        }
        if (TransportResult::STOPPED === $r->result->outcome && null === $r->error && 'body' === $r->mode) {
            $r->error = new MediaError('media_fetch_failed', 'The download failed');
        }

        return $r;
    }

    private static function tooLarge(int $limit): MediaError
    {
        return new MediaError('media_too_large', sprintf('The file is larger than the limit of %d bytes', $limit));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }
}
