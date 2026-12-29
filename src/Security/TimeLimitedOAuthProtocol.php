<?php

declare(strict_types=1);

namespace FluxImporter\Security;

/**
 * Optional, beside `OAuthProtocol` (whose signatures don't change, so an older Flux Importer Pro still loads): a
 * protocol that can bound one token request (connectors.md §3.6, Wave 7). The token sources a media download's header
 * call uses (`Media\DownloadAuthoriser`) have 20 s for a refresh: a 15 s token request and a 5 s write margin. With a
 * protocol that implements this, `OAuthTokenSource` asks it to give the request at most those 15 s; with one that
 * doesn't, it calls `refresh()` and `clientCredentials()` as a fetch does, and a slow token endpoint can at worst cost
 * the record a deferral.
 */
interface TimeLimitedOAuthProtocol
{
    /**
     * As `OAuthProtocol::refresh()`, the whole call (a retry included) given at most `$timeoutSeconds`.
     *
     * @param  array<string, mixed> $credential
     * @return array{accessToken: string, refreshToken?: string, expiresAt?: int, refreshExpiresAt?: int,
     *     scope?: string}
     * @throws OAuthInvalidGrant                           On `invalid_grant`.
     * @throws \FluxImporter\Sources\Provider\ProviderError Any other failure.
     */
    public function refreshWithin(
        array $credential,
        ?string $clientSecret,
        string $refreshToken,
        int $timeoutSeconds
    ): array;

    /**
     * As `OAuthProtocol::clientCredentials()`, within `$timeoutSeconds`.
     *
     * @param  array<string, mixed> $credential
     * @return array{accessToken: string, refreshToken?: string, expiresAt?: int, refreshExpiresAt?: int,
     *     scope?: string}
     * @throws \FluxImporter\Sources\Provider\ProviderError On failure.
     */
    public function clientCredentialsWithin(array $credential, string $clientSecret, int $timeoutSeconds): array;
}
