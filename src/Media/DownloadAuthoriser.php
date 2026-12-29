<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use Closure;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\SuppliesDownloadHeaders;
use Throwable;

/**
 * The `Authorization` headers of one step's media downloads (template-format.md §12.3, connectors.md §3.6, Wave 7;
 * EmDash's `engine/download-auth.ts`): it asks the job's source provider (`SuppliesDownloadHeaders`) for a URL's
 * origin and keeps the answer for the step, in memory only.
 *
 * - One call per origin per step: the answer is cached, a null, a thrown error and a malformed answer all as null.
 *   Only the outcome is kept, never an error or its message, which could quote a secret.
 * - A cached header is reused while its `expiresAt` is absent or more than `REUSE_LEAD_SECONDS` away; a header is used
 *   for the download it was asked for whatever its `expiresAt`.
 * - `$fresh` (after a `401` from the header's origin) asks again, bypassing the cache, once per origin per step. A
 *   fresh answer that is null, throws, is malformed or comes past the cap refuses the origin for the step, as does
 *   `refuse()` (the fresh header got a `401` too, or a second re-ask).
 * - At most `MAX_CALLS` calls per step, fresh ones included; past it, null without a call.
 * - A token source that can't answer now (`ProviderError::waiting()`, `ProviderError::tooLate()`) is let through,
 *   with nothing of its message, and nothing is cached: `MediaImporter` defers the record.
 *
 * Each call gets token sources built for it (`$tokens`), with the 20 s allowance of a header call: the step's first
 * call has the deadline `max(media deadline, now + 20 s + 2 s)`, so an expired token is refreshed even when little
 * media time is left, and later calls the media deadline; both capped at the step's stop point.
 */
final class DownloadAuthoriser
{
    /** Calls per step over all origins, fresh re-asks included (EmDash's `MAX_HEADER_CALLS`). */
    public const MAX_CALLS = 50;

    /** The longest header value sent. */
    public const MAX_LENGTH = 8192;

    /** A cached header is reused while its `expiresAt` is more than this away (EmDash's `HEADER_REUSE_LEAD_MS`). */
    public const REUSE_LEAD_SECONDS = 60;

    /** A header call's token request: its token sources' threshold, and its limit on a `TimeLimitedOAuthProtocol`. */
    public const TOKEN_REQUEST_SECONDS = 15;

    /** A header call's token sources' write margin. */
    public const TOKEN_WRITE_MARGIN_SECONDS = 5;

    /** A header call's token sources: a 15 s token request and a 5 s write margin (EmDash's `HEADER_TOKEN_ALLOWANCE_MS`). */
    public const TOKEN_ALLOWANCE_SECONDS = self::TOKEN_REQUEST_SECONDS + self::TOKEN_WRITE_MARGIN_SECONDS;

    /**
     * Added to the first call's deadline: the time the call spends (taking the lock, reading the stored credential)
     * before its token source checks the threshold (EmDash's `HEADER_TOKEN_MARGIN_MS`).
     */
    public const TOKEN_MARGIN_SECONDS = 2;

    /** Visible ASCII, space and tab, 1 to `MAX_LENGTH` of them. */
    private const VALUE = '/^[\x20-\x7E\t]{1,8192}$/D';

    private int $calls = 0;

    /** @var array<string, array{authorization: string, expiresAt: ?float}|null> Each origin's answer, by origin. */
    private array $cache = [];

    /** @var array<string, true> The origins refused for the step. */
    private array $refused = [];

    /** @var array<string, true> The origins asked again with `$fresh`. */
    private array $reasked = [];

    /**
     * @param array<string, mixed>                                                      $config
     * @param array<string, string>                                                     $secrets
     * @param Closure(float): array<string, \FluxImporter\Sources\Provider\TokenSource> $tokens
     * @param Closure(): float                                                          $clock
     */
    private function __construct(
        private readonly ?SuppliesDownloadHeaders $provider,
        private readonly array $config,
        private readonly array $secrets,
        private readonly Closure $tokens,
        private readonly Closure $clock,
        private readonly float $mediaDeadline,
        private readonly float $stopAt
    ) {
    }

    /**
     * The authoriser of a step whose job's source is `$provider`'s, with the source's config and secrets: a no-op
     * unless the provider implements `SuppliesDownloadHeaders`. `$tokens` builds the token sources for one header
     * call, given its deadline (Unix seconds); `$clock` is the closure clock `AttachmentRefresher` and `MediaFetcher`
     * use; `$mediaDeadline` is the step's media deadline and `$stopAt` its stop point (its lease's end less
     * `JobRunner::LEASE_MARGIN_SECONDS`), both Unix seconds.
     *
     * @param array<string, mixed>                                                      $config
     * @param array<string, string>                                                     $secrets
     * @param Closure(float): array<string, \FluxImporter\Sources\Provider\TokenSource> $tokens
     * @param Closure(): float                                                          $clock
     */
    public static function forJob(
        ?SourceProviderInterface $provider,
        array $config,
        array $secrets,
        Closure $tokens,
        Closure $clock,
        float $mediaDeadline,
        float $stopAt
    ): self {
        return new self(
            $provider instanceof SuppliesDownloadHeaders ? $provider : null,
            $config,
            $secrets,
            $tokens,
            $clock,
            $mediaDeadline,
            $stopAt,
        );
    }

    /**
     * An authoriser that never asks anyone.
     */
    public static function none(): self
    {
        return new self(null, [], [], static fn (float $deadline): array => [], static fn (): float => 0.0, 0.0, 0.0);
    }

    /**
     * Whether it can ask anyone at all.
     */
    public function active(): bool
    {
        return null !== $this->provider;
    }

    /**
     * Whether `headerFor($url, $fresh)` would call the provider, rather than answer from the cache, a refusal or the
     * cap: a call counts against the step's time (`MediaImporter::MIN_LEFT_SECONDS`).
     */
    public function wouldCall(string $url, bool $fresh = false): bool
    {
        $origin = $this->originOf($url);
        if (null === $this->provider || null === $origin || isset($this->refused[$origin])) {
            return false;
        }
        if ($this->calls >= self::MAX_CALLS) {
            return false;
        }

        return $fresh ? ! isset($this->reasked[$origin]) : ! $this->reusable($origin);
    }

    /**
     * The header for `$url`'s origin, or null for none. `$fresh` asks again after a `401` from that origin.
     *
     * @throws ProviderError `waiting()` or `tooLate()` when the provider's token source can't answer now; nothing is
     *                       cached, and the error carries none of the provider's message.
     */
    public function headerFor(string $url, bool $fresh = false): ?string
    {
        $origin = $this->originOf($url);
        if (null === $this->provider || null === $origin || isset($this->refused[$origin])) {
            return null;
        }
        if (! $fresh && $this->reusable($origin)) {
            return $this->cache[$origin]['authorization'] ?? null;
        }
        if (($fresh && isset($this->reasked[$origin])) || $this->calls >= self::MAX_CALLS) {
            // A second re-ask, or one past the cap, refuses the origin; a first ask past the cap gets no header.
            if ($fresh) {
                $this->refused[$origin] = true;
            }
            return null;
        }
        $now = (float) ($this->clock)();
        $deadline = 0 === $this->calls
            ? max($this->mediaDeadline, $now + self::TOKEN_ALLOWANCE_SECONDS + self::TOKEN_MARGIN_SECONDS)
            : $this->mediaDeadline;
        ++$this->calls;
        if ($fresh) {
            $this->reasked[$origin] = true;
        }
        try {
            $answer = $this->provider->downloadHeaders(
                $this->config,
                $this->secrets,
                ($this->tokens)(min($deadline, $this->stopAt)),
                $origin,
                $fresh,
            );
        } catch (ProviderError $e) {
            if (null !== $e->retryAt || $e->tooLate) {
                // The token source can't answer now: the record waits for the next step, which asks again.
                unset($this->reasked[$origin]);
                throw null !== $e->retryAt ? ProviderError::waiting($e->retryAt) : ProviderError::tooLate('the source');
            }
            $answer = null;
        } catch (Throwable) {
            $answer = null;
        }
        $header = self::wellFormed($answer);
        if (null === $header) {
            $this->cache[$origin] = null;
            if ($fresh) {
                $this->refused[$origin] = true;
            }
            return null;
        }
        $this->cache[$origin] = [
            'authorization' => $header['authorization'],
            'expiresAt' => isset($header['expiresAt']) ? Attachment::expiry($header['expiresAt']) : null,
        ];

        return $header['authorization'];
    }

    /**
     * Refuses `$url`'s origin for the step: later downloads to it go without asking and make no request.
     */
    public function refuse(string $url): void
    {
        $origin = $this->originOf($url);
        if (null !== $origin) {
            $this->refused[$origin] = true;
        }
    }

    /**
     * Whether `$url`'s origin is refused for the step.
     */
    public function isRefused(string $url): bool
    {
        $origin = $this->originOf($url);

        return null !== $origin && isset($this->refused[$origin]);
    }

    /**
     * The answer as a header, or null when it is malformed: `authorization` 1 to 8,192 characters of visible ASCII,
     * space and tab (`^[\x20-\x7E\t]{1,8192}$`) without a space or tab at either end, and `expiresAt`, when present, a
     * string (one that isn't ISO 8601 with `Z` or an offset is ignored by the cache, as if absent).
     *
     * @return array{authorization: string, expiresAt?: string}|null
     */
    public static function wellFormed(mixed $answer): ?array
    {
        if (! is_array($answer)) {
            return null;
        }
        $value = $answer['authorization'] ?? null;
        if (! is_string($value) || 1 !== preg_match(self::VALUE, $value)) {
            return null;
        }
        if (in_array($value[0], [' ', "\t"], true) || in_array($value[strlen($value) - 1], [' ', "\t"], true)) {
            return null;
        }
        $header = ['authorization' => $value];
        if (array_key_exists('expiresAt', $answer)) {
            if (! is_string($answer['expiresAt'])) {
                return null;
            }
            $header['expiresAt'] = $answer['expiresAt'];
        }

        return $header;
    }

    /**
     * A URL's origin as `new URL(url).origin` writes it, the string given to the provider: scheme, lower-cased host
     * (an IPv6 address in brackets) and the port when it isn't the scheme's default ("https://pim.example.com",
     * "https://pim.example.com:8443"). Two URLs have the same origin here exactly when their `ResolvedUrl::origin()`
     * is the same, which is what a redirect's hop compares.
     *
     * @throws ProviderError For a URL the guard can't parse.
     */
    public static function origin(string $url): string
    {
        $parsed = UrlGuard::parse($url);
        $host = str_contains($parsed['host'], ':') ? '[' . $parsed['host'] . ']' : $parsed['host'];
        $default = 'https' === $parsed['scheme'] ? 443 : 80;

        return $parsed['scheme'] . '://' . $host . ($parsed['port'] === $default ? '' : ':' . $parsed['port']);
    }

    private function originOf(string $url): ?string
    {
        try {
            return self::origin($url);
        } catch (ProviderError) {
            return null;
        }
    }

    /**
     * Whether the origin's cached answer can be used again: a null, or a header whose `expiresAt` is absent or more
     * than `REUSE_LEAD_SECONDS` away.
     */
    private function reusable(string $origin): bool
    {
        if (! array_key_exists($origin, $this->cache)) {
            return false;
        }
        $expiry = $this->cache[$origin]['expiresAt'] ?? null;

        return null === $expiry || $expiry - (float) ($this->clock)() > self::REUSE_LEAD_SECONDS;
    }
}
