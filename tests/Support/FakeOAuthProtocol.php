<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use FluxImporter\Security\OAuthProtocol;

/**
 * An `OAuthProtocol` whose answers a test sets, counting each call. Each answer is a closure, so a test can throw
 * (`OAuthInvalidGrant`, a `ProviderError`) or act as a concurrent request while the call is "in flight".
 * `$log` records each token request by its method's name; `FakeTimeLimitedOAuthProtocol` adds the time-limited
 * methods.
 */
class FakeOAuthProtocol implements OAuthProtocol
{
    /** @var array<string, int> */
    public array $calls = [
        'exchange' => 0,
        'refresh' => 0,
        'clientCredentials' => 0,
        'revoke' => 0,
        'requireLicence' => 0,
        'refreshWithin' => 0,
        'clientCredentialsWithin' => 0,
    ];

    /** @var list<string> Each token request's method (`refresh`, `refreshWithin 15`, …), in order. */
    public array $log = [];

    /** @var list<array<string, mixed>> */
    public array $revoked = [];

    /** @var (Closure(array<string, mixed>, ?string, string, string, string): array<string, mixed>)|null */
    public ?Closure $onExchange = null;

    /** @var (Closure(array<string, mixed>, ?string, string): array<string, mixed>)|null */
    public ?Closure $onRefresh = null;

    /** @var (Closure(array<string, mixed>, string): array<string, mixed>)|null */
    public ?Closure $onClientCredentials = null;

    /** @var (Closure(): void)|null */
    public ?Closure $gate = null;

    /** @var (Closure(string): void)|null Runs on revoke, with the token; may throw, as a failing revoke would. */
    public ?Closure $onRevoke = null;

    /** @var array<string, string> */
    public array $fixedScopes = [
        'google'  => 'https://www.googleapis.com/auth/spreadsheets.readonly',
        'shopify' => 'read_products,read_content',
    ];

    /** @var (Closure(string, string, string): bool)|null */
    public ?Closure $verify = null;

    public function profiles(): array
    {
        return ['oauth2-client' => ['generic', 'shopify'], 'oauth2-code' => ['generic', 'google', 'shopify']];
    }

    public function fixedScope(string $profile): ?string
    {
        return $this->fixedScopes[$profile] ?? null;
    }

    public function authorizeUrl(array $credential, string $redirectUri, string $state, string $challenge, ?string $scope): string
    {
        return 'https://auth.example.com/authorize?' . http_build_query(array_filter([
            'client_id'      => $credential['clientId'] ?? '',
            'redirect_uri'   => $redirectUri,
            'state'          => $state,
            'code_challenge' => $challenge,
            'scope'          => $scope,
        ], static fn (?string $v): bool => null !== $v));
    }

    public function issuerOf(string $profile): ?array
    {
        return 'google' === $profile ? ['issuer' => 'https://accounts.google.com', 'required' => true] : null;
    }

    public function verifyCallback(string $profile, string $rawQuery, string $clientSecret): bool
    {
        if (null !== $this->verify) {
            return ($this->verify)($profile, $rawQuery, $clientSecret);
        }

        return ShopifyHmac::verify($rawQuery, $clientSecret);
    }

    public function exchange(array $credential, ?string $clientSecret, string $code, string $verifier, string $redirectUri): array
    {
        $this->calls['exchange']++;

        return null === $this->onExchange
            ? ['accessToken' => 'test-exchanged-access-not-real', 'refreshToken' => 'test-exchanged-refresh-not-real']
            : ($this->onExchange)($credential, $clientSecret, $code, $verifier, $redirectUri);
    }

    public function refresh(array $credential, ?string $clientSecret, string $refreshToken): array
    {
        $this->calls['refresh']++;
        $this->log[] = 'refresh';

        return null === $this->onRefresh
            ? ['accessToken' => 'new-access']
            : ($this->onRefresh)($credential, $clientSecret, $refreshToken);
    }

    public function clientCredentials(array $credential, string $clientSecret): array
    {
        $this->calls['clientCredentials']++;
        $this->log[] = 'clientCredentials';

        return null === $this->onClientCredentials
            ? ['accessToken' => 'test-client-access-not-real']
            : ($this->onClientCredentials)($credential, $clientSecret);
    }

    public function revoke(array $credential, ?string $clientSecret, string $token): void
    {
        $this->calls['revoke']++;
        $this->revoked[] = ['credential' => $credential, 'token' => $token, 'clientSecret' => $clientSecret];
        if (null !== $this->onRevoke) {
            ($this->onRevoke)($token);
        }
    }

    public function requireLicence(): void
    {
        $this->calls['requireLicence']++;
        if (null !== $this->gate) {
            ($this->gate)();
        }
    }
}
