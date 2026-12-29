<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Security;

use Closure;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\TokenSource;

/**
 * One OAuth credential's token source (connectors.md §10.5), for the URL source and Pro's connectors.
 *
 * `get()` asks the licence gate first, then answers the stored access token while it is more than 60 s from expiry.
 * Otherwise, in this order:
 *
 * 1. it takes the credential's lock without waiting: a request that finds it held yields (`ProviderError::waiting`,
 *    2 s later), so a fetch step isn't spent sleeping, and a picker route answers 503;
 * 2. it reads the token state again: a sign-in marked `needsReconnect` stops with Reconnect, even with a token that
 *    looks fresh; otherwise it uses a token another holder wrote meanwhile;
 * 3. it calls the protocol's `refresh` (a sign-in) or `clientCredentials`, never retried once sent;
 * 4. it writes the new state, built from the answer by the carry-over rules (`fromAnswer()`), retrying until it lands
 *    or the deadline 10 s before the lock expires;
 * 5. it releases the lock.
 *
 * `invalid_grant` sets `needsReconnect`, and every source using the credential then fails with `AUTH_FAILED`. So does
 * a sign-in with no refresh token that expires or gets a `401`, which keeps its tokens so a later delete or Disconnect
 * can still revoke them. With too little of the fetch left to refresh, `get()` answers the stored token if it hasn't
 * expired yet; `invalidate()` never does. Otherwise it fails with `ProviderError::tooLate()`, before anything is sent.
 *
 * A media download's header call (`Media\DownloadAuthoriser`, template-format.md §12.3) builds its token sources with a
 * shorter allowance, `$requestSeconds` 15 and `$writeMarginSeconds` 5, so they refuse a refresh only with less than
 * 20 s to their deadline. With a protocol that implements `TimeLimitedOAuthProtocol`, such a source also gives the
 * token request itself those 15 s (`refreshWithin()`, `clientCredentialsWithin()`); with one that doesn't, or without
 * `$requestSeconds` (a fetch's sources), it calls `refresh()` and `clientCredentials()`.
 */
final class OAuthTokenSource implements TokenSource
{
    /** A token this close to expiry is refreshed first (`OAUTH_TOKEN_SKEW_MS`). */
    public const SKEW_SECONDS = 60;

    /** A waiter yields for this long. */
    public const RETRY_SECONDS = 2.0;

    /**
     * The longest a token request takes (connectors.md §10.5: capped at 30 s, by Flux Importer Pro's own deadline).
     * Here it only feeds the threshold: a refresh doesn't start with less than this and the write margin left.
     */
    public const TOKEN_REQUEST_SECONDS = 30;

    /**
     * The token this source last answered, which `invalidate()` replaces. Before it has answered one, `invalidate()`
     * replaces the stored token.
     */
    private ?string $last = null;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): float|null $now      The clock, in seconds.
     * @param float|null            $deadline When the fetch using this source must end (epoch seconds), or null
     *                                        outside a fetch. A token request doesn't start when less than its own
     *                                        time and the write margin is left (connectors.md §10.4).
     * @param int|null              $requestSeconds     A token request's time, for the threshold; set, it is also
     *                                                  the request's own limit on a `TimeLimitedOAuthProtocol`. Null:
     *                                                  `TOKEN_REQUEST_SECONDS`, and no limit is passed.
     * @param int|null              $writeMarginSeconds The write margin, for the threshold; null:
     *                                                  `OAuthTokenStore::WRITE_MARGIN_SECONDS`.
     */
    public function __construct(
        private readonly string $name,
        private readonly CredentialStore $credentials,
        private readonly OAuthTokenStore $store,
        private readonly ?OAuthProtocol $protocol,
        ?Closure $now = null,
        private readonly ?float $deadline = null,
        private readonly ?int $requestSeconds = null,
        private readonly ?int $writeMarginSeconds = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function kind(): string
    {
        return $this->described()['kind'];
    }

    public function profile(): string
    {
        return $this->described()['profile'];
    }

    public function shop(): ?string
    {
        return $this->described()['shop'];
    }

    public function get(): string
    {
        return $this->token(false);
    }

    public function invalidate(): string
    {
        return $this->token(true);
    }

    /**
     * The token state an answer gives (connectors.md §10.3 step 5, §10.5 step 4), built from the answer, never laid
     * over the stored state. With `$stored` (a refresh): `expiresAt` only from the answer; `refreshToken` and
     * `refreshExpiresAt` replaced together when the answer has a refresh token, else both kept; `scope` the answer's,
     * else the stored one; `connectedAt` and `connectedBy` kept. Without (a code exchange or a client-credentials
     * grant): `scope` the answer's, else the scope requested, else none.
     *
     * @param  array<string, mixed>      $answer
     * @param  array<string, mixed>|null $stored
     * @return array<string, mixed>
     */
    public static function fromAnswer(array $answer, ?array $stored, ?string $requestedScope): array
    {
        $out = ['accessToken' => (string) ($answer['accessToken'] ?? '')];
        $refresh = is_string($answer['refreshToken'] ?? null) && '' !== $answer['refreshToken'];
        if ($refresh) {
            $out['refreshToken'] = $answer['refreshToken'];
        } elseif (null !== $stored && is_string($stored['refreshToken'] ?? null)) {
            $out['refreshToken'] = $stored['refreshToken'];
        }
        $expiresAt = self::epochSeconds($answer['expiresAt'] ?? null);
        if (null !== $expiresAt) {
            $out['expiresAt'] = $expiresAt;
        }
        $refreshExpiresAt = self::epochSeconds($answer['refreshExpiresAt'] ?? null);
        if ($refresh && null !== $refreshExpiresAt) {
            $out['refreshExpiresAt'] = $refreshExpiresAt;
        } elseif (! $refresh && null !== $stored && is_int($stored['refreshExpiresAt'] ?? null)) {
            $out['refreshExpiresAt'] = $stored['refreshExpiresAt'];
        }
        $scope = is_string($answer['scope'] ?? null) && '' !== $answer['scope']
            ? $answer['scope']
            : (null === $stored ? $requestedScope : ($stored['scope'] ?? null));
        if (is_string($scope) && '' !== $scope) {
            $out['scope'] = $scope;
        }
        foreach (['connectedAt', 'connectedBy'] as $key) {
            if (null !== $stored && isset($stored[$key])) {
                $out[$key] = $stored[$key];
            }
        }

        return $out;
    }

    /**
     * A time the protocol answered, as the epoch seconds the store keeps: an int, a float or a numeric string, and a
     * value past 1e11 (a time in milliseconds, around 1.8e12 today) divided by 1,000. Anything else is no time.
     */
    public static function epochSeconds(mixed $value): ?int
    {
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        if (! is_finite((float) $value) || $value <= 0) {
            return null;
        }

        return (int) floor($value >= 1e11 ? $value / 1000 : $value);
    }

    /**
     * The scope a grant asks for: the credential's, or its profile's fixed one.
     *
     * @param array<string, string> $fields
     */
    public static function requestedScope(array $fields, ?OAuthProtocol $protocol): ?string
    {
        return $fields['scope'] ?? $protocol?->fixedScope($fields['profile'] ?? 'generic');
    }

    /**
     * @throws ProviderError PRO_REQUIRED without a protocol, the waiter's CONNECT_FAILED, and the rest that
     *                       `TokenSource` lists.
     */
    private function token(bool $force): string
    {
        if (null === $this->protocol) {
            throw ProviderError::proRequired();
        }
        $this->protocol->requireLicence();
        $credential = $this->credential();
        $state = $this->read();
        $this->checkReconnect($state);
        $fresh = $force ? null : $this->fresh($state);
        if (null !== $fresh) {
            $this->last = $fresh;
            return $fresh;
        }
        // Too late in the fetch to refresh, but not yet expired (the 60 s skew aside): it may still outlast the fetch
        // (connectors.md §10.4). `invalidate()` never takes this path: the provider refused that token.
        $unexpired = $force ? null : $this->unexpired($state);
        if (null !== $unexpired && $this->tooLate()) {
            $this->last = $unexpired;
            return $unexpired;
        }

        // The token the caller was refused with: the one this source last answered, or else the stored one.
        $stale = $this->last ?? ($state['accessToken'] ?? null);
        $held = $this->store->tryLock($this->name);
        if (null === $held) {
            throw ProviderError::waiting($this->clock() + self::RETRY_SECONDS);
        }
        try {
            $state = $this->read();
            $this->checkReconnect($state);
            $fresh = $this->fresh($state);
            $replaced = null !== $state && $state['accessToken'] !== $stale;
            // Another holder refreshed while this one waited: its token is used.
            $token = null !== $fresh && (! $force || $replaced)
                ? $fresh
                : $this->renew($credential, $state, $held['deadline']);
            $this->last = $token;
            return $token;
        } finally {
            $this->store->release($this->name, $held['token']);
        }
    }

    /**
     * Steps 3 and 4: asks the provider, then writes the answer.
     *
     * @param  array{kind: string, fields: array<string, string>, clientSecret: ?string} $credential
     * @param  array<string, mixed>|null                                                 $state
     * @throws ProviderError AUTH_FAILED, CONNECT_FAILED, and what the protocol throws.
     */
    private function renew(array $credential, ?array $state, float $deadline): string
    {
        /** @var OAuthProtocol $protocol */
        $protocol = $this->protocol;
        $fields = $credential['fields'];
        $call = ['kind' => $credential['kind']] + $fields;
        $identity = CredentialStore::identity($credential['kind'], $fields);
        if (CredentialStore::OAUTH_CLIENT === $credential['kind']) {
            $this->checkTimeLeft();
            $answer = null !== $this->requestSeconds && $protocol instanceof TimeLimitedOAuthProtocol
                ? $protocol->clientCredentialsWithin($call, (string) $credential['clientSecret'], $this->requestSeconds)
                : $protocol->clientCredentials($call, (string) $credential['clientSecret']);
            $tokens = self::fromAnswer($answer, null, self::requestedScope($fields, $protocol));
        } else {
            if (null === $state) {
                throw new ProviderError('AUTH_FAILED', sprintf(
                    'Connect %s: it has no sign-in yet (Credentials, below the sources)',
                    $this->name,
                ), 403);
            }
            if (! is_string($state['refreshToken'] ?? null)) {
                $this->markReconnect($state, $identity, $deadline);
                throw $this->reconnect();
            }
            // Before sending: once sent, the provider may rotate the refresh token, so the answer is always written,
            // under the lock's own deadline, however late it comes.
            $this->checkTimeLeft();
            try {
                $answer = null !== $this->requestSeconds && $protocol instanceof TimeLimitedOAuthProtocol
                    ? $protocol->refreshWithin(
                        $call,
                        $credential['clientSecret'],
                        $state['refreshToken'],
                        $this->requestSeconds,
                    )
                    : $protocol->refresh($call, $credential['clientSecret'], $state['refreshToken']);
            } catch (OAuthInvalidGrant) {
                $this->markReconnect($state, $identity, $deadline);
                throw $this->reconnect();
            }
            $tokens = self::fromAnswer($answer, $state, null);
        }
        if ('' === $tokens['accessToken']) {
            throw new ProviderError('AUTH_FAILED', 'The provider didn\'t answer with an OAuth token');
        }
        if ('identity-changed' === $this->store->write($this->name, $tokens, $identity, $deadline)) {
            throw new ProviderError(
                'CONNECT_FAILED',
                sprintf('Credential "%s" changed while its token was refreshed; try again', $this->name),
            );
        }

        return (string) $tokens['accessToken'];
    }

    /**
     * Fails, before anything is sent, when the fetch's deadline leaves less than a token request and the write margin.
     * The error is marked (`ProviderError::$tooLate`), so a header call can tell it from the provider's other failures.
     *
     * @throws ProviderError CONNECT_FAILED (`ProviderError::tooLate()`).
     */
    private function checkTimeLeft(): void
    {
        if ($this->tooLate()) {
            throw ProviderError::tooLate($this->name);
        }
    }

    /**
     * Whether the fetch's deadline leaves less than a token request and the write margin.
     */
    private function tooLate(): bool
    {
        $needed = ($this->requestSeconds ?? self::TOKEN_REQUEST_SECONDS)
            + ($this->writeMarginSeconds ?? OAuthTokenStore::WRITE_MARGIN_SECONDS);

        return null !== $this->deadline && $this->clock() + $needed > $this->deadline;
    }

    /**
     * Marks the credential as needing a new sign-in. A write that doesn't land changes nothing for the caller: the
     * provider refused the sign-in either way, so the reconnect error still goes out, and the next use asks again.
     *
     * @param array<string, mixed> $state
     */
    private function markReconnect(array $state, string $identity, float $deadline): void
    {
        try {
            $this->store->write($this->name, ['needsReconnect' => true] + $state, $identity, $deadline);
        } catch (ProviderError $e) {
            // Past the write deadline: see above.
            unset($e);
        }
    }

    /**
     * The credential's kind, profile and (a `shopify` one's) shop, from its fields: nothing secret is opened.
     *
     * @return array{kind: string, profile: string, shop: ?string}
     * @throws ProviderError CREDENTIAL_MISSING.
     */
    private function described(): array
    {
        $info = $this->credentials->info($this->name);
        if (null === $info || ! in_array($info['kind'], CredentialStore::OAUTH_KINDS, true)) {
            throw new ProviderError('CREDENTIAL_MISSING', sprintf('Credential "%s" does not exist', $this->name), 409);
        }
        $fields = is_array($info['fields'] ?? null) ? $info['fields'] : [];
        $profile = (string) ($fields['profile'] ?? 'generic');
        // Stored lower-cased (connectors.md §10.2); lower-cased again for a record written before that rule.
        $shop = 'shopify' === $profile && is_string($fields['shop'] ?? null) && '' !== $fields['shop']
            ? strtolower($fields['shop'])
            : null;

        return ['kind' => $info['kind'], 'profile' => $profile, 'shop' => $shop];
    }

    /**
     * @return array{kind: string, fields: array<string, string>, clientSecret: ?string}
     * @throws ProviderError CREDENTIAL_MISSING, CREDENTIALS_UNAVAILABLE.
     */
    private function credential(): array
    {
        try {
            $credential = $this->credentials->oauth($this->name);
        } catch (CredentialError $e) {
            throw new ProviderError($e->errorCode, $e->getMessage(), $e->status);
        }
        if (null === $credential) {
            throw new ProviderError('CREDENTIAL_MISSING', $this->credentials->has($this->name)
                ? sprintf('Credential "%s" can\'t be read, as the site\'s keys changed; set it again', $this->name)
                : sprintf('Credential "%s" does not exist', $this->name), 409);
        }
        if (CredentialStore::OAUTH_CLIENT === $credential['kind'] && null === $credential['clientSecret']) {
            throw new ProviderError('CREDENTIAL_MISSING', sprintf(
                'Credential "%s" has no client secret; set it again',
                $this->name,
            ), 409);
        }

        return $credential;
    }

    /**
     * @return array<string, mixed>|null
     * @throws ProviderError CREDENTIALS_UNAVAILABLE.
     */
    private function read(): ?array
    {
        try {
            return $this->store->read($this->name);
        } catch (CredentialError $e) {
            throw new ProviderError($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    /**
     * The stored access token while it is more than 60 s from expiry (or has no expiry); null otherwise.
     *
     * @param array<string, mixed>|null $state
     */
    private function fresh(?array $state): ?string
    {
        if (null === $state) {
            return null;
        }
        $expires = $state['expiresAt'] ?? null;
        if (is_int($expires) && $expires - $this->clock() <= self::SKEW_SECONDS) {
            return null;
        }

        return (string) $state['accessToken'];
    }

    /**
     * The stored access token while it has an expiry that hasn't passed yet; null otherwise.
     *
     * @param array<string, mixed>|null $state
     */
    private function unexpired(?array $state): ?string
    {
        $expires = $state['expiresAt'] ?? null;

        return null !== $state && is_int($expires) && $expires > $this->clock() ? (string) $state['accessToken'] : null;
    }

    /**
     * @param array<string, mixed>|null $state
     * @throws ProviderError AUTH_FAILED once the provider refused the saved sign-in.
     */
    private function checkReconnect(?array $state): void
    {
        if (true === ($state['needsReconnect'] ?? false)) {
            throw $this->reconnect();
        }
    }

    private function reconnect(): ProviderError
    {
        return new ProviderError(
            'AUTH_FAILED',
            sprintf('Reconnect %s: the provider no longer accepts the saved sign-in', $this->name),
            403,
        );
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }
}
