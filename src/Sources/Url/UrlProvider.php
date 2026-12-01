<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use stdClass;

/**
 * The built-in URL source (spec U11-U21): EmDash's `downloadSource` (`sources/fetcher.ts:218-329`) and
 * `guardedFetch` (`sources/net.ts:257-303`), one step at a time.
 *
 * A step sends one GET (and follows at most 5 redirects, each checked and pinned by the guard), streams the body to
 * the part file, and ends `changed` or `unchanged` once the body is whole, or `more` when the step's time runs out
 * and the server can resume (`Accept-Ranges: bytes`, a strong `ETag`, a known length). The next step asks for the rest
 * with `Range` and `If-Range`. A part file is never complete until its byte count matches.
 *
 * Its config is `{url}`; at fetch time the runner adds `credentialHeader`, and the value is `secrets.credential`.
 */
final class UrlProvider implements SourceProviderInterface
{
    public const KIND = 'url';

    /** The most of a failed reply's body that is read for the error it names (`fetcher.ts:332`). */
    public const REMOTE_ERROR_MAX_BYTES = 8192;

    private const REMOTE_MESSAGE_MAX_CHARS = 500;

    private const REMOTE_CODE = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    private const REDIRECTS = [301, 302, 303, 307, 308];

    public function __construct(private readonly UrlGuard $guard, private readonly HttpTransport $transport)
    {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function guard(): UrlGuard
    {
        return $this->guard;
    }

    /**
     * `{url}`, the URL normalised and checked without DNS (`plugin/sources.ts:290-299`).
     *
     * @throws ProviderError URL_BLOCKED, or BAD_CONFIG for any other key.
     */
    public function parseConfig(array $config): array
    {
        $url = $config['url'] ?? null;
        if (! is_string($url) || [] !== array_diff(array_keys($config), ['url'])) {
            throw ProviderError::badConfig('A URL source\'s config is {url}');
        }

        return ['url' => $this->guard->checkWithoutDns($url)];
    }

    public function fetchStep(FetchStepInput $in): FetchStepResult
    {
        $limits = $in->limits;
        $start = $in->now();
        $stepDeadline = $start + $limits->stepBudget();
        $headersDeadline = min($start + $limits->connectSeconds, $stepDeadline);
        $cursor = $in->cursor;
        $part = $in->partPath;

        clearstatcache(true, $part);
        $offset = null !== $cursor && is_file($part) ? (int) filesize($part) : 0;
        $total = is_int($cursor['total'] ?? null) ? $cursor['total'] : null;
        $resumeTag = is_string($cursor['etag'] ?? null) ? $cursor['etag'] : null;
        $resuming = $offset > 0 && null !== $total && null !== $resumeTag && $offset <= $total;
        if ($resuming && $offset === $total) {
            // The step that wrote the last byte was killed before it could say so.
            $status = (int) ($cursor['status'] ?? 200);
            return $this->finished($in, $status, $resumeTag, self::text($cursor['lastModified'] ?? null));
        }
        if (! $resuming) {
            $offset = 0;
            self::write($part, '');
        }

        $headers = [];
        $credentialHeader = $in->config['credentialHeader'] ?? null;
        $credentialHeader = is_string($credentialHeader) ? $credentialHeader : null;
        if (null !== $credentialHeader && isset($in->secrets['credential'])) {
            $headers[$credentialHeader] = $in->secrets['credential'];
        }
        $conditional = false;
        if (null === $cursor && null !== $in->previous && ! $in->force) {
            if (null !== $in->previous->etag) {
                $headers['If-None-Match'] = $in->previous->etag;
            }
            if (null !== $in->previous->lastModified) {
                $headers['If-Modified-Since'] = $in->previous->lastModified;
            }
            $conditional = isset($headers['If-None-Match']) || isset($headers['If-Modified-Since']);
        }
        if ($resuming) {
            $headers['Range'] = 'bytes=' . $offset . '-';
            $headers['If-Range'] = (string) $resumeTag;
        }

        $url = (string) ($in->config['url'] ?? '');
        $previousOrigin = null;
        for ($hop = 0;; $hop++) {
            $target = $this->guard->check($url);
            if (null !== $previousOrigin && $target->origin() !== $previousOrigin && null !== $credentialHeader) {
                unset($headers[$credentialHeader]);
            }
            $previousOrigin = $target->origin();
            $r = $this->exchange($target, $headers, $headersDeadline, $stepDeadline, [
                'conditional' => $conditional,
                'resuming'    => $resuming,
                'offset'      => $offset,
                'total'       => $total,
                'etag'        => $resumeTag,
                'maxBytes'    => $limits->maxBytes,
                'part'        => $part,
                'yieldAt'     => null === $limits->yieldAfter() ? null : $start + $limits->yieldAfter(),
                'now'         => $in->now,
            ]);
            if ('redirect' !== $r->mode) {
                break;
            }
            if (UrlGuard::MAX_REDIRECTS === $hop) {
                $message = sprintf('More than %d redirects', UrlGuard::MAX_REDIRECTS);
                throw new ProviderError('TOO_MANY_REDIRECTS', $message);
            }
            $url = self::resolve((string) $r->location, $target->url);
        }

        return $this->outcome($in, $r, $target, $start, $headersDeadline);
    }

    /**
     * One request: decides on the response's head, and streams its body to the part file or, for a failure, keeps up
     * to 8,192 bytes of it.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $ctx
     */
    private function exchange(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        array $ctx
    ): stdClass {
        $r = (object) [
            'mode'     => null,
            'status'   => 0,
            'headers'  => [],
            'location' => null,
            'error'    => null,
            'body'     => '',
            'overflow' => false,
            'handle'   => null,
            'start'    => 0,
            'written'  => 0,
            'total'    => null,
            'etag'     => null,
            'modified' => null,
            'resume'   => false,
            'yielded'  => false,
            'result'   => null,
        ];
        $maxBytes = (int) $ctx['maxBytes'];
        $onHead = static function (int $status, array $h) use ($r, $ctx, $maxBytes): bool {
            $r->status = $status;
            $r->headers = $h;
            if (in_array($status, self::REDIRECTS, true) && isset($h['location'])) {
                $r->mode = 'redirect';
                $r->location = $h['location'];
                return false;
            }
            if (304 === $status && $ctx['conditional']) {
                $r->mode = 'unchanged';
                return false;
            }
            if ($status < 200 || $status > 299) {
                $r->mode = 'error';
                return str_starts_with(strtolower($h['content-type'] ?? ''), 'application/json');
            }
            $encoding = strtolower(trim($h['content-encoding'] ?? ''));
            if ('' !== $encoding && 'identity' !== $encoding) {
                $r->error = ProviderError::fetchFailed(sprintf(
                    'The server sent a %s-encoded body, which was not asked for',
                    $encoding,
                ));
                return false;
            }
            $append = false;
            if (206 === $status) {
                $range = self::contentRange($h['content-range'] ?? '');
                if (! $ctx['resuming']) {
                    $r->error = ProviderError::fetchFailed('The server answered a range that was not asked for');
                    return false;
                }
                if (
                    null === $range || $range['start'] !== $ctx['offset'] || $range['total'] !== $ctx['total']
                    || ($h['etag'] ?? null) !== $ctx['etag']
                ) {
                    $r->mode = 'restart';
                    return false;
                }
                $r->total = $range['total'];
                $append = true;
            } else {
                $r->total = self::length($h['content-length'] ?? null);
            }
            if (null !== $r->total && $r->total > $maxBytes) {
                $r->error = ProviderError::tooLarge($maxBytes);
                return false;
            }
            $r->etag = self::text($h['etag'] ?? null);
            $r->modified = self::text($h['last-modified'] ?? null);
            $r->resume = 'bytes' === strtolower(trim($h['accept-ranges'] ?? ''))
                && null !== $r->etag && ! str_starts_with($r->etag, 'W/') && null !== $r->total;
            $r->start = $append ? (int) $ctx['offset'] : 0;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
            $handle = fopen((string) $ctx['part'], $append ? 'ab' : 'wb');
            if (false === $handle) {
                $r->error = ProviderError::fetchFailed('The fetched file could not be written');
                return false;
            }
            $r->handle = $handle;
            $r->mode = 'body';
            return true;
        };
        $yieldAt = $ctx['yieldAt'];
        $now = $ctx['now'];
        $onBody = static function (string $chunk) use ($r, $maxBytes, $yieldAt, $now): bool {
            if ('body' === $r->mode && $r->resume && null !== $yieldAt && $now() >= $yieldAt) {
                // A web request's step (spec C15): the part file holds a prefix, and the next step resumes it.
                $r->yielded = true;
                return false;
            }
            if ('error' === $r->mode) {
                if (strlen($r->body) + strlen($chunk) > self::REMOTE_ERROR_MAX_BYTES) {
                    $r->overflow = true;
                    return false;
                }
                $r->body .= $chunk;
                return true;
            }
            if ($r->start + $r->written + strlen($chunk) > $maxBytes) {
                $r->error = ProviderError::tooLarge($maxBytes);
                return false;
            }
            $handle = $r->handle;
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fwrite
            if (! is_resource($handle) || fwrite($handle, $chunk) !== strlen($chunk)) {
                $r->error = ProviderError::fetchFailed('The fetched file could not be written');
                return false;
            }
            $r->written += strlen($chunk);
            return true;
        };

        $r->result = $this->transport->get($target, $headers, $headersDeadline, $deadline, $onHead, $onBody);
        if (null !== $r->handle) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
            fclose($r->handle);
            $r->handle = null;
        }

        return $r;
    }

    /**
     * @throws ProviderError When the step failed.
     */
    private function outcome(
        FetchStepInput $in,
        stdClass $r,
        ResolvedUrl $target,
        float $start,
        float $headersDeadline
    ): FetchStepResult {
        if ($r->error instanceof ProviderError) {
            throw $r->error;
        }
        /** @var TransportResult $result */
        $result = $r->result;
        $limits = $in->limits;
        $outOfTime = sprintf('The download did not finish within %d s', $limits->totalSeconds);

        if ('unchanged' === $r->mode && null !== $in->previous) {
            return FetchStepResult::unchanged($in->previous->with([
                'at'           => LastFetch::iso($in->now()),
                'status'       => 304,
                'etag'         => self::text($r->headers['etag'] ?? null) ?? $in->previous->etag,
                'lastModified' => self::text($r->headers['last-modified'] ?? null) ?? $in->previous->lastModified,
            ]));
        }
        if ('error' === $r->mode) {
            $whole = TransportResult::COMPLETE === $result->outcome && ! $r->overflow;
            $remote = $whole ? self::remoteError($r->body) : null;
            throw new ProviderError(
                'HTTP_ERROR',
                sprintf(
                    'The server answered HTTP %d%s',
                    $r->status,
                    null === $remote ? '' : ': ' . $remote['code'] . ': ' . $remote['message'],
                ),
                503,
                $r->status,
                $remote,
            );
        }
        if ('restart' === $r->mode) {
            self::write($in->partPath, '');
            return FetchStepResult::more([]);
        }
        if ('body' !== $r->mode) {
            $late = [TransportResult::HEADERS_TIMEOUT, TransportResult::DEADLINE];
            if (in_array($result->outcome, $late, true)) {
                $waited = $headersDeadline - $start;
                if ($waited < $limits->connectSeconds && $limits->lastStep()) {
                    throw ProviderError::fetchFailed($outOfTime);
                }
                throw ProviderError::fetchFailed(sprintf('No response within %d s', (int) round($waited)));
            }
            throw ProviderError::fetchFailed(sprintf(
                'Could not fetch from %s: %s',
                $target->host,
                '' === $result->error ? 'no response' : $result->error,
            ));
        }

        $size = $r->start + $r->written;
        $short = null !== $r->total && $size < $r->total;
        if (TransportResult::COMPLETE === $result->outcome && ! $short) {
            if (null !== $r->total && $size !== $r->total) {
                throw ProviderError::fetchFailed(sprintf(
                    'The response is %d bytes, not the %d it announced',
                    $size,
                    $r->total,
                ));
            }
            return $this->finished($in, 206 === $r->status ? 200 : $r->status, $r->etag, $r->modified);
        }
        if ($r->yielded) {
            return FetchStepResult::more([
                'etag'         => $r->etag,
                'lastModified' => $r->modified,
                'total'        => $r->total,
                'status'       => 206 === $r->status ? 200 : $r->status,
            ]);
        }
        if (TransportResult::DEADLINE === $result->outcome) {
            if ($limits->lastStep()) {
                throw ProviderError::fetchFailed($outOfTime);
            }
            if ($r->resume) {
                return FetchStepResult::more([
                    'etag'         => $r->etag,
                    'lastModified' => $r->modified,
                    'total'        => $r->total,
                    'status'       => 206 === $r->status ? 200 : $r->status,
                ]);
            }
            throw new ProviderError('TIMEOUT', sprintf(
                'The download from %s did not finish within %d s, the most one step can take on this site (PHP\'s '
                . 'max_execution_time), and the server can\'t resume downloads. Fetch it with WP-CLI '
                . '(wp flux-importer fetch), or serve it through Flux Relay.',
                $target->host,
                (int) round($limits->stepSeconds),
            ));
        }
        if ($short) {
            throw ProviderError::fetchFailed(sprintf(
                'The response from %s ended after %d of %d bytes',
                $target->host,
                $size,
                (int) $r->total,
            ));
        }

        throw ProviderError::fetchFailed(sprintf(
            'The download from %s failed: %s',
            $target->host,
            '' === $result->error ? 'the connection closed' : $result->error,
        ));
    }

    /**
     * The part file is whole: changed, or unchanged when its SHA-256 is the previous fetch's (`fetcher.ts:315-323`).
     */
    private function finished(FetchStepInput $in, int $status, ?string $etag, ?string $lastModified): FetchStepResult
    {
        clearstatcache(true, $in->partPath);
        $bytes = (int) filesize($in->partPath);
        $sha256 = (string) hash_file('sha256', $in->partPath);
        $at = LastFetch::iso($in->now());
        $previous = $in->previous;
        if (null !== $previous && ! $in->force && $sha256 === $previous->sha256 && $bytes === $previous->bytes) {
            return FetchStepResult::unchanged(new LastFetch(
                $at,
                $status,
                $etag,
                $lastModified,
                $sha256,
                $bytes,
                $previous->stagedId,
                $previous->records,
            ));
        }

        return FetchStepResult::changed(new LastFetch($at, $status, $etag, $lastModified, $sha256, $bytes, ''));
    }

    /**
     * The `{error: {code, message}}` of a failed JSON reply (`readRemoteError`, `fetcher.ts:342-385`): the code an
     * upper-case identifier, the message without control or format characters, cut to 500 characters.
     *
     * @return array{code: string, message: string}|null
     */
    private static function remoteError(string $body): ?array
    {
        $parsed = json_decode($body, true);
        $error = is_array($parsed) ? ($parsed['error'] ?? null) : null;
        if (! is_array($error) || ! is_string($error['code'] ?? null) || ! is_string($error['message'] ?? null)) {
            return null;
        }
        if (1 !== preg_match(self::REMOTE_CODE, $error['code'])) {
            return null;
        }
        $message = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $error['message']);
        if (! is_string($message)) {
            return null;
        }
        $message = mb_substr($message, 0, self::REMOTE_MESSAGE_MAX_CHARS, 'UTF-8');

        return '' === $message ? null : ['code' => $error['code'], 'message' => $message];
    }

    /**
     * `Content-Range: bytes <first>-<last>/<total>`.
     *
     * @return array{start: int, total: int}|null
     */
    private static function contentRange(string $value): ?array
    {
        if (1 !== preg_match('/^\s*bytes\s+(\d+)-(\d+)\/(\d+)\s*$/i', $value, $m)) {
            return null;
        }
        $total = (int) $m[3];

        return (int) $m[2] === $total - 1 ? ['start' => (int) $m[1], 'total' => $total] : null;
    }

    /**
     * The declared length, or null when there is none usable (`bodyLength`, `fetcher.ts:88-96`).
     */
    private static function length(?string $value): ?int
    {
        if (null === $value || 1 !== preg_match('/^\s*(\d{1,18})\s*$/', $value, $m)) {
            return null;
        }

        return (int) $m[1];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }

    /**
     * A redirect's target against the URL that answered (RFC 3986 section 5.2, without dot-segment removal, which
     * the server does).
     */
    private static function resolve(string $location, string $base): string
    {
        $location = trim($location);
        if (1 === preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $location)) {
            return $location;
        }
        $parts = (array) wp_parse_url($base);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }
        $host = (string) ($parts['host'] ?? '');
        $authority = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = (string) ($parts['path'] ?? '/');
        if (str_starts_with($location, '/')) {
            return $authority . $location;
        }
        if (str_starts_with($location, '?')) {
            return $authority . $path . $location;
        }
        if ('' === $location || str_starts_with($location, '#')) {
            return $base;
        }

        return $authority . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    private static function write(string $path, string $content): void
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
        if (false === file_put_contents($path, $content)) {
            throw ProviderError::fetchFailed('The fetched file could not be written');
        }
    }
}
