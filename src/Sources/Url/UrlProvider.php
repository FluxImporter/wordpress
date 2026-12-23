<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Url;

use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\TokenSource;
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
 *
 * An OAuth credential (connectors.md §10.5) comes as the token source `tokens().credential` instead: every request,
 * every page included, sends `Authorization: Bearer <token>`, dropped like a header credential on a redirect to
 * another origin. After a `401` the step calls `invalidate()` once and asks again; a second `401` is `AUTH_FAILED`.
 */
final class UrlProvider implements SourceProviderInterface
{
    public const KIND = 'url';

    /** The most of a failed reply's body that is read for the error it names (`fetcher.ts:332`). */
    public const REMOTE_ERROR_MAX_BYTES = 8192;

    /** The most bytes one page of a paged fetch may have (`pageCap()`), as EmDash caps a page on Workers. */
    public const PAGE_MAX_BYTES = 8 * 1024 * 1024;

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
        // The block FetchRunner keeps is Paging::of()'s, which takes it back as a source block.
        $paged = Paging::of($in->config['paged'] ?? null);
        if (null !== $paged) {
            return $this->pagedStep($in, $paged);
        }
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
            return $this->finished(
                $in,
                $status,
                $resumeTag,
                self::text($cursor['lastModified'] ?? null),
                contentType: self::text($cursor['contentType'] ?? null),
            );
        }
        if (! $resuming) {
            $offset = 0;
            self::write($part, '');
        }

        $headers = [];
        $tokens = self::tokenSource($in);
        $credentialHeader = null === $tokens ? $in->config['credentialHeader'] ?? null : 'Authorization';
        $credentialHeader = is_string($credentialHeader) ? $credentialHeader : null;
        if (null !== $tokens) {
            $headers['Authorization'] = 'Bearer ' . $tokens->get();
        } elseif (null !== $credentialHeader && isset($in->secrets['credential'])) {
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

        for ($attempt = 0;; $attempt++) {
            $url = (string) ($in->config['url'] ?? '');
            $sent = $headers;
            $previousOrigin = null;
            for ($hop = 0;; $hop++) {
                $target = $this->guard->check($url);
                if (null !== $previousOrigin && $target->origin() !== $previousOrigin && null !== $credentialHeader) {
                    unset($sent[$credentialHeader]);
                }
                $previousOrigin = $target->origin();
                $r = $this->exchange($target, $sent, $headersDeadline, $stepDeadline, [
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
            if (null === $tokens || 'error' !== $r->mode || 401 !== $r->status) {
                break;
            }
            if ($attempt > 0) {
                throw self::refused($target->host);
            }
            $headers['Authorization'] = 'Bearer ' . $tokens->invalidate();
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
            'type'     => null,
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
            $r->type = self::mediaType($h['content-type'] ?? null);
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
            if ($r->resume && null !== $yieldAt && $now() >= $yieldAt) {
                // A web request's step (spec C15): the part file holds a prefix, and the next step resumes it. The
                // chunk is written first, so a body whose first bytes come after the yield still moves on.
                $r->yielded = true;
                return false;
            }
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
                'pages'        => 1,
                'paged'        => null,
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
            return $this->finished(
                $in,
                206 === $r->status ? 200 : $r->status,
                $r->etag,
                $r->modified,
                contentType: $r->type,
            );
        }
        if ($r->yielded) {
            return FetchStepResult::more([
                'etag'         => $r->etag,
                'lastModified' => $r->modified,
                'total'        => $r->total,
                'status'       => 206 === $r->status ? 200 : $r->status,
                'contentType'  => $r->type,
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
                    'contentType'  => $r->type,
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
     * `$pages` are the page requests the fetch made, `$paged` the `Paging::key` of a paged fetch, and `$contentType`
     * the media type the server named.
     */
    private function finished(
        FetchStepInput $in,
        int $status,
        ?string $etag,
        ?string $lastModified,
        int $pages = 1,
        ?string $paged = null,
        ?string $contentType = null
    ): FetchStepResult {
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
                null,
                $pages,
                $paged,
                $contentType,
            ));
        }

        return FetchStepResult::changed(new LastFetch(
            $at,
            $status,
            $etag,
            $lastModified,
            $sha256,
            $bytes,
            '',
            null,
            null,
            $pages,
            $paged,
            $contentType,
        ));
    }

    /**
     * A step of a paged fetch (`source.paging`, `template-format.md` §10; EmDash `downloadPaged` and `readPages`): it
     * requests pages one at a time, each whole within the step, and appends what each adds to the merged file (page
     * 1's document around the records for JSON, the non-blank lines for JSON Lines). Every page sends the credential
     * and no validator; the upload limit counts every byte received and the 120 s total every page. The cursor says
     * where the fetch stands after the last whole page: the next URL, the pages and records read, the URLs requested
     * and the part file's length, which a later step cuts the file back to, so a step killed mid-page redoes that page.
     *
     * A page the step's time cuts is asked for again by the next step; the first page of a step that can't finish
     * within it fails with `TIMEOUT`. A web request's step stops after the page that passes its yield time.
     *
     * @param  array{format: string, records: ?string, paging: array<string, mixed>} $paged
     * @throws ProviderError When the fetch fails.
     */
    private function pagedStep(FetchStepInput $in, array $paged): FetchStepResult
    {
        $limits = $in->limits;
        $start = $in->now();
        $stepDeadline = $start + $limits->stepBudget();
        $yieldAt = null === $limits->yieldAfter() ? null : $start + $limits->yieldAfter();
        $source = (string) ($in->config['url'] ?? '');
        $origin = (string) Paging::origin($source);
        $paging = $paged['paging'];
        $fresh = [
            'paged'       => true,
            'next'        => Paging::firstUrl($paging, $source),
            'index'       => 0,
            'withRecords' => 0,
            'read'        => 0,
            'requested'   => [],
            'received'    => 0,
            'written'     => 0,
            'tail'        => null,
            'status'      => 200,
        ];
        $c = $in->cursor;
        if (! is_array($c) || true !== ($c['paged'] ?? null) || ! self::cut($in->partPath, (int) $c['written'])) {
            $c = $fresh;
            self::write($in->partPath, '');
        }

        $headers = [];
        $tokens = self::tokenSource($in);
        $credentialHeader = $in->config['credentialHeader'] ?? null;
        if (null !== $tokens) {
            $headers['Authorization'] = 'Bearer ' . $tokens->get();
        } elseif (is_string($credentialHeader) && isset($in->secrets['credential'])) {
            $headers[$credentialHeader] = $in->secrets['credential'];
        }
        $maxPages = Paging::maxPages($paging);
        $pagesThisStep = 0;
        for (;;) {
            if ($pagesThisStep > 0 && $in->now() >= $stepDeadline) {
                return FetchStepResult::more($c);
            }
            $url = (string) $c['next'];
            $index = (int) $c['index'];
            $page = $this->authorizedPage($in, $tokens, $url, $index, $headers, $stepDeadline, (int) $c['received']);
            if (null === $page) {
                if ($limits->lastStep()) {
                    throw ProviderError::fetchFailed(sprintf(
                        'The download did not finish within %d s',
                        $limits->totalSeconds,
                    ));
                }
                if ($pagesThisStep > 0) {
                    return FetchStepResult::more($c);
                }
                throw new ProviderError('TIMEOUT', sprintf(
                    'Page %d from %s did not finish within %d s, the most one step can take on this site (PHP\'s '
                    . 'max_execution_time). Fetch the source with WP-CLI (wp flux-importer fetch %s '
                    . '--template=<the template\'s id or name>), which has no time limit.',
                    $index + 1,
                    self::hostOf($url),
                    (int) round($limits->stepSeconds),
                    (string) ($in->config['sourceId'] ?? '<source>'),
                ));
            }
            $pagesThisStep++;
            $c['requested'][] = Paging::requestKey($url);
            $c['received'] = (int) $c['received'] + strlen($page['body']);
            $c['status'] = $page['status'];
            $parsed = Paging::parsePage($paged['format'], $paged['records'], $page['body'], $index);
            if (0 === $parsed['records']) {
                // Rule 1: an empty page ends the feed, and adds nothing but page 1's document.
                self::append($in->partPath, $c, $parsed, $paged);
                $c['index'] = $index + 1;
                break;
            }
            if ((int) $c['withRecords'] === $maxPages) {
                throw new ProviderError('TOO_MANY_PAGES', sprintf(
                    'The feed has more than %d %s with records, the most source.paging.maxPages allows',
                    $maxPages,
                    1 === $maxPages ? 'page' : 'pages',
                ), 413);
            }
            $c['withRecords'] = (int) $c['withRecords'] + 1;
            // Before the page is merged: merging page 1 changes its document.
            $next = Paging::nextUrl(
                $paging,
                $url,
                $page['headers'],
                $parsed['body'],
                $parsed['records'],
                (int) $c['read'],
                $index,
                $origin,
            );
            self::append($in->partPath, $c, $parsed, $paged);
            $c['read'] = (int) $c['read'] + $parsed['records'];
            $c['index'] = $index + 1;
            if (null === $next) {
                break;
            }
            $earlier = array_search(Paging::requestKey($next), $c['requested'], true);
            if (false !== $earlier) {
                // EmDash Ruling 35: a next URL already requested would loop until maxPages.
                throw new ProviderError('INVALID_SOURCE', sprintf(
                    'Page %d\'s next page is page %d again, so the feed would never end',
                    $index + 1,
                    (int) $earlier + 1,
                ), 400);
            }
            $c['next'] = $next;
            if (null !== $yieldAt && $in->now() >= $yieldAt) {
                return FetchStepResult::more($c);
            }
        }
        if ('json' === $paged['format']) {
            self::appendText($in->partPath, (string) $c['tail'], (int) $c['written']);
        }

        // No content type: a paged source's template already names its format, so nothing proposes one from it.
        return $this->finished($in, (int) $c['status'], null, null, (int) $c['index'], Paging::key($paged));
    }

    /**
     * One page, read whole: its request, and the redirects it follows (each checked and pinned by the guard, the
     * credential dropped from the first hop to another origin on). Null when the step's time cuts it.
     *
     * @param  array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}|null
     * @throws ProviderError When the page fails: HTTP_ERROR, TOO_LARGE, TOO_MANY_REDIRECTS, FETCH_FAILED, URL_BLOCKED.
     */
    private function page(
        FetchStepInput $in,
        string $url,
        int $index,
        array $headers,
        float $stepDeadline,
        int $received
    ): ?array {
        $limits = $in->limits;
        // Each page is held and decoded in memory, so one page has a cap of its own (review I2, EmDash's per-page
        // cap on Workers): whichever limit is the lower one is the one the error names.
        $cap = self::pageCap();
        $left = min($limits->maxBytes - $received, $cap);
        $pageStart = $in->now();
        $headersDeadline = min($pageStart + $limits->connectSeconds, $stepDeadline);
        $credentialHeader = isset($in->tokens()['credential'])
            ? 'Authorization'
            : $in->config['credentialHeader'] ?? null;
        $tooLarge = $cap < $limits->maxBytes - $received
            ? new ProviderError(
                'TOO_LARGE',
                sprintf('Page %d is larger than %d bytes, the most one page may be on this site', $index + 1, $cap),
                413,
            )
            : new ProviderError(
                'TOO_LARGE',
                sprintf('The pages are larger than the limit of %d bytes in all', $limits->maxBytes),
                413,
            );
        $previousOrigin = null;
        for ($hop = 0;; $hop++) {
            $target = $this->guard->check($url);
            if (null !== $previousOrigin && $target->origin() !== $previousOrigin && is_string($credentialHeader)) {
                unset($headers[$credentialHeader]);
            }
            $previousOrigin = $target->origin();
            $r = self::pageState();
            $onHead = static function (int $status, array $h) use ($r, $left, $tooLarge): bool {
                $r->status = $status;
                $r->headers = $h;
                if (in_array($status, self::REDIRECTS, true) && isset($h['location'])) {
                    $r->mode = 'redirect';
                    $r->location = $h['location'];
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
                $r->total = self::length($h['content-length'] ?? null);
                if (null !== $r->total && $r->total > $left) {
                    $r->error = $tooLarge;
                    return false;
                }
                $r->mode = 'body';
                return true;
            };
            $onBody = static function (string $chunk) use ($r, $left, $tooLarge): bool {
                $limit = 'error' === $r->mode ? self::REMOTE_ERROR_MAX_BYTES : $left;
                if (strlen($r->body) + strlen($chunk) > $limit) {
                    if ('error' === $r->mode) {
                        $r->overflow = true;
                    } else {
                        $r->error = $tooLarge;
                    }
                    return false;
                }
                $r->body .= $chunk;
                return true;
            };
            $result = $this->transport->get($target, $headers, $headersDeadline, $stepDeadline, $onHead, $onBody);
            if ($r->error instanceof ProviderError) {
                throw $r->error;
            }
            if ('redirect' !== $r->mode) {
                break;
            }
            if (UrlGuard::MAX_REDIRECTS === $hop) {
                throw new ProviderError(
                    'TOO_MANY_REDIRECTS',
                    sprintf('More than %d redirects', UrlGuard::MAX_REDIRECTS),
                );
            }
            $url = self::resolve((string) $r->location, $target->url);
        }

        if ('error' === $r->mode) {
            $whole = TransportResult::COMPLETE === $result->outcome && ! $r->overflow;
            $remote = $whole ? self::remoteError($r->body) : null;
            throw new ProviderError(
                'HTTP_ERROR',
                sprintf(
                    'Page %d: the server answered HTTP %d%s',
                    $index + 1,
                    $r->status,
                    null === $remote ? '' : ': ' . $remote['code'] . ': ' . $remote['message'],
                ),
                503,
                $r->status,
                $remote,
            );
        }
        $late = in_array($result->outcome, [TransportResult::HEADERS_TIMEOUT, TransportResult::DEADLINE], true);
        if ('body' !== $r->mode) {
            if ($late && $headersDeadline < $pageStart + $limits->connectSeconds) {
                // The step's time ran out before the headers came, not the 15 s they have.
                return null;
            }
            if ($late) {
                throw ProviderError::fetchFailed(sprintf('No response within %d s', $limits->connectSeconds));
            }
            throw ProviderError::fetchFailed(sprintf(
                'Could not fetch from %s: %s',
                $target->host,
                '' === $result->error ? 'no response' : $result->error,
            ));
        }
        if (TransportResult::DEADLINE === $result->outcome) {
            return null;
        }
        $size = strlen($r->body);
        if (TransportResult::COMPLETE !== $result->outcome) {
            throw ProviderError::fetchFailed(sprintf(
                'The download from %s failed: %s',
                $target->host,
                '' === $result->error ? 'the connection closed' : $result->error,
            ));
        }
        if (null !== $r->total && $size !== $r->total) {
            throw ProviderError::fetchFailed(sprintf(
                'The response from %s is %d bytes, not the %d it announced',
                $target->host,
                $size,
                $r->total,
            ));
        }

        return ['status' => $r->status, 'headers' => $r->headers, 'body' => $r->body];
    }

    /**
     * One page with an OAuth credential's token: after a `401`, the token source's `invalidate()` once and the page
     * again, with the new token kept in `$headers` for the pages after it; a second `401` is `AUTH_FAILED`.
     *
     * @param  array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}|null
     * @throws ProviderError As page() does, and AUTH_FAILED (`refused()`).
     */
    private function authorizedPage(
        FetchStepInput $in,
        ?TokenSource $tokens,
        string $url,
        int $index,
        array &$headers,
        float $stepDeadline,
        int $received
    ): ?array {
        try {
            return $this->page($in, $url, $index, $headers, $stepDeadline, $received);
        } catch (ProviderError $e) {
            if (null === $tokens || 'HTTP_ERROR' !== $e->errorCode || 401 !== $e->responseStatus) {
                throw $e;
            }
        }
        $headers['Authorization'] = 'Bearer ' . $tokens->invalidate();
        try {
            return $this->page($in, $url, $index, $headers, $stepDeadline, $received);
        } catch (ProviderError $e) {
            if ('HTTP_ERROR' === $e->errorCode && 401 === $e->responseStatus) {
                $e = self::refused(self::hostOf($url));
            }
            throw $e;
        }
    }

    private static function tokenSource(FetchStepInput $in): ?TokenSource
    {
        $tokens = $in->tokens()['credential'] ?? null;

        return $tokens instanceof TokenSource ? $tokens : null;
    }

    /**
     * A second `401` after a new token (connectors.md §10.5).
     */
    private static function refused(string $host): ProviderError
    {
        return new ProviderError(
            'AUTH_FAILED',
            sprintf('%s refused the sign-in (HTTP 401), even with a new token', $host),
            403,
            401,
        );
    }

    /**
     * Appends what a page adds to the merged file and counts it in the cursor's `written`. JSON: page 1's document up
     * to its records array (its end kept as `tail`), then the page's records; JSON Lines: its kept lines.
     *
     * @param array<string, mixed>                                                  $c      The cursor.
     * @param array{body: mixed, records: int, items: list<mixed>, lines: string}   $parsed
     * @param array{format: string, records: ?string, paging: array<string, mixed>} $paged
     * @throws ProviderError INVALID_SOURCE when page 1 can't be written back; FETCH_FAILED when the file can't be.
     */
    private static function append(string $part, array &$c, array $parsed, array $paged): void
    {
        $text = $parsed['lines'];
        if ('json' === $paged['format']) {
            $text = '';
            if (0 === (int) $c['index']) {
                [$head, $c['tail']] = Paging::frame($parsed['body'], $paged['records']);
                $text = $head;
            }
            if ([] !== $parsed['items']) {
                $text .= ((int) $c['read'] > 0 ? ',' : '') . Paging::itemsJson($parsed['items']);
            }
        }
        self::appendText($part, $text, (int) $c['written']);
        $c['written'] = (int) $c['written'] + strlen($text);
    }

    /**
     * The most bytes one page may have: 8 MiB (EmDash's per-page cap on Workers), or a sixteenth of PHP's memory
     * limit when that is less, since a page is held whole and decoded to objects several times its size.
     */
    public static function pageCap(): int
    {
        $memory = self::bytesOf((string) ini_get('memory_limit'));

        return $memory > 0 ? min(self::PAGE_MAX_BYTES, intdiv($memory, 16)) : self::PAGE_MAX_BYTES;
    }

    /**
     * An ini size (`128M`, `1G`, `-1`) in bytes; 0 for none.
     */
    private static function bytesOf(string $value): int
    {
        $value = strtolower(trim($value));
        if (1 !== preg_match('/^(\d+)([kmg]?)$/', $value, $m)) {
            return 0;
        }
        $n = (int) $m[1];

        return match ($m[2]) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /**
     * Appends to the part file, which must hold exactly `$written` bytes: another request that replaced this fetch
     * would have deleted or rewritten it, and its pages must not be staged as a whole feed.
     *
     * @throws ProviderError FETCH_FAILED.
     */
    private static function appendText(string $path, string $text, ?int $written = null): void
    {
        clearstatcache(true, $path);
        if (null !== $written && (! is_file($path) || (int) filesize($path) !== $written)) {
            throw ProviderError::fetchFailed('The fetched file changed during the fetch; fetch the source again');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
        if ('' !== $text && false === file_put_contents($path, $text, FILE_APPEND)) {
            throw ProviderError::fetchFailed('The fetched file could not be written');
        }
    }

    /**
     * Cuts the part file back to `$length`, the bytes the cursor counts (a step killed after it wrote more). False
     * when the file is shorter, or gone: the fetch then starts again.
     */
    private static function cut(string $path, int $length): bool
    {
        clearstatcache(true, $path);
        if (! is_file($path) || (int) filesize($path) < $length) {
            return false;
        }
        if ((int) filesize($path) === $length) {
            return true;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $handle = fopen($path, 'r+b');
        if (false === $handle) {
            return false;
        }
        $cut = ftruncate($handle, max(0, $length));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
        fclose($handle);
        clearstatcache(true, $path);

        return $cut;
    }

    /**
     * What a page's request learns, which its callbacks fill in.
     */
    private static function pageState(): stdClass
    {
        return (object) [
            'mode'     => null,
            'status'   => 0,
            'headers'  => [],
            'location' => null,
            'error'    => null,
            'body'     => '',
            'overflow' => false,
            'total'    => null,
        ];
    }

    private static function hostOf(string $url): string
    {
        try {
            return UrlGuard::parse($url)['host'];
        } catch (ProviderError) {
            return 'the source';
        }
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
     * A `Content-Type`'s media type, lower-case and without parameters (`application/jsonl`); null when there is none
     * or it isn't `type/subtype`.
     */
    private static function mediaType(?string $value): ?string
    {
        $type = strtolower(trim(explode(';', (string) $value, 2)[0]));

        return 1 === preg_match('/^[a-z0-9!#$&^_.+-]{1,64}\/[a-z0-9!#$&^_.+-]{1,127}$/D', $type) ? $type : null;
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
