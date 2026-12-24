<?php

declare(strict_types=1);

namespace FluxImporter\Security;

/**
 * The OAuth protocol Flux Importer Pro supplies (connectors.md §10, design appendix §10.1): pure functions, with no
 * storage. The free plugin owns everything stateful (credentials, tokens, the refresh lock, the state records and the
 * routes) and, with no protocol registered (`OAuthProtocols`), keeps OAuth credentials but refuses to use them with
 * `PRO_REQUIRED`.
 *
 * `$credential` is a credential's fields without its secret, `kind` included: `kind`, `profile`, `clientId`,
 * `clientAuth`, and as its profile has them `tokenUrl`, `authorizeUrl`, `shop`, `scope` and `audience`
 * (connectors.md §10.2). The client secret comes apart, and is null for a public client.
 *
 * A token answer is `{accessToken, refreshToken?, expiresAt?, refreshExpiresAt?, scope?}` taken from the body alone
 * (fixtures README, "Which layer checks what"): times are Unix epoch **seconds** (the clock when the answer arrived
 * plus `expires_in` or `refresh_token_expires_in`), and a key is absent when the body has no value for it. The core
 * fills in the requested scope and carries values over on refresh (§10.3 step 5, §10.5 step 4).
 *
 * Failures are `ProviderError`s with the codes of connectors.md §10.7 (`AUTH_FAILED`, `CONNECT_FAILED`), whose
 * messages never quote a token, code, verifier or secret; an `invalid_grant` is `OAuthInvalidGrant`.
 */
interface OAuthProtocol
{
    /**
     * The profiles each kind offers, as Pro supports them.
     *
     * @return array{'oauth2-client': list<string>, 'oauth2-code': list<string>}
     */
    public function profiles(): array;

    /**
     * The one scope a profile always asks for (`google`, `shopify`); null for a profile whose scope the credential
     * gives (`generic`). It is part of the credential's identity.
     */
    public function fixedScope(string $profile): ?string;

    /**
     * The authorisation URL, byte for byte as `authorize-urls.json` pins it (connectors.md §10.3 step 2, §10.9).
     *
     * @param array<string, mixed> $credential
     */
    public function authorizeUrl(
        array $credential,
        string $redirectUri,
        string $state,
        string $challenge,
        ?string $scope
    ): string;

    /**
     * The profile's issuer and whether its provider requires `iss` on the callback (RFC 9207 §2.4, connectors.md
     * §10.3, D28): `{issuer, required}`, or null for a profile with no issuer, which accepts an absent `iss` and
     * doesn't compare a present one. The core never hard-codes an issuer. Pro's `issuerOf(profile)`, as on EmDash.
     *
     * @return array{issuer: string, required: bool}|null
     */
    public function issuerOf(string $profile): ?array;

    /**
     * Whether a callback's signature verifies: Shopify's `hmac` over the raw query string (connectors.md §10.9).
     */
    public function verifyCallback(string $profile, string $rawQuery, string $clientSecret): bool;

    /**
     * Exchanges an authorisation code (§10.3 step 4).
     *
     * @param  array<string, mixed> $credential
     * @return array{accessToken: string, refreshToken?: string, expiresAt?: int, refreshExpiresAt?: int,
     *     scope?: string}
     * @throws OAuthInvalidGrant                           On `invalid_grant`.
     * @throws \FluxImporter\Sources\Provider\ProviderError Any other failure.
     */
    public function exchange(
        array $credential,
        ?string $clientSecret,
        string $code,
        string $verifier,
        string $redirectUri
    ): array;

    /**
     * Refreshes a sign-in (§10.5 step 3). Never retried once its request was sent.
     *
     * @param  array<string, mixed> $credential
     * @return array{accessToken: string, refreshToken?: string, expiresAt?: int, refreshExpiresAt?: int,
     *     scope?: string}
     * @throws OAuthInvalidGrant                           On `invalid_grant`.
     * @throws \FluxImporter\Sources\Provider\ProviderError Any other failure.
     */
    public function refresh(array $credential, ?string $clientSecret, string $refreshToken): array;

    /**
     * Asks for a client-credentials token (§10.5 step 3).
     *
     * @param  array<string, mixed> $credential
     * @return array{accessToken: string, refreshToken?: string, expiresAt?: int, refreshExpiresAt?: int,
     *     scope?: string}
     * @throws \FluxImporter\Sources\Provider\ProviderError On failure.
     */
    public function clientCredentials(array $credential, string $clientSecret): array;

    /**
     * Revokes a token (Google, RFC 7009) on Disconnect, and before a connected sign-in is deleted or re-identified;
     * does nothing for a profile without revocation. It returns when Google answers `200`, or `400` with
     * `error=invalid_token` (the grant is already gone), and throws a masked error on no answer, a timeout or any
     * other status. The core reports that as `failed` and deletes the tokens either way (connectors.md §10.5).
     *
     * @param array<string, mixed> $credential
     * @throws \FluxImporter\Sources\Provider\ProviderError When the grant wasn't revoked.
     */
    public function revoke(array $credential, ?string $clientSecret, string $token): void;

    /**
     * The licence gate, asked before every OAuth route and every token use.
     *
     * @throws \FluxImporter\Sources\Provider\ProviderError 403 with `LICENCE_REQUIRED`, `LICENCE_LAPSED`,
     *                                                      `LICENCE_REVOKED`, `LICENCE_NOT_FOUND` or
     *                                                      `LICENCE_UNREACHABLE`.
     */
    public function requireLicence(): void;
}
