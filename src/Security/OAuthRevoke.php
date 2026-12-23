<?php

declare(strict_types=1);

namespace FluxImporter\Security;

use Throwable;

/**
 * Revoking a sign-in's grant at its provider, best-effort (connectors.md §10.5): on Disconnect, and before deleting a
 * connected sign-in or changing its identity. Only a profile that has revocation revokes (Google, RFC 7009); a
 * failure never stops the tokens from going.
 */
final class OAuthRevoke
{
    /** The provider was asked, and answered without an error. */
    public const REVOKED = 'revoked';

    /** The provider was asked, and the request failed. */
    public const FAILED = 'failed';

    /** Nothing could ask: no protocol (no Pro), its licence gate refused, or the site's key can't open the tokens. */
    public const UNAVAILABLE = 'unavailable';

    /** The sign-in's profile has no revoke endpoint (generic, Shopify): its grant stays valid at the provider. */
    public const UNSUPPORTED = 'unsupported';

    /**
     * Whether a credential's grant can be revoked: a sign-in (`oauth2-code`) whose profile has revocation.
     *
     * @param array<string, string> $fields
     */
    public static function revocable(string $kind, array $fields): bool
    {
        return CredentialStore::OAUTH_CODE === $kind && 'google' === ($fields['profile'] ?? null);
    }

    /**
     * Asks the provider to revoke the stored grant: the refresh token when one is stored, else the access token.
     * Never throws.
     *
     * @param  array<string, string> $fields
     * @param  array<string, mixed>  $stored The stored tokens.
     * @return string REVOKED, FAILED or UNAVAILABLE.
     */
    public static function attempt(
        ?OAuthProtocol $protocol,
        string $kind,
        array $fields,
        ?string $clientSecret,
        array $stored
    ): string {
        if (null === $protocol) {
            return self::UNAVAILABLE;
        }
        try {
            $protocol->requireLicence();
        } catch (Throwable) {
            return self::UNAVAILABLE;
        }
        $token = is_string($stored['refreshToken'] ?? null) ? $stored['refreshToken'] : $stored['accessToken'] ?? '';
        try {
            $protocol->revoke(['kind' => $kind] + $fields, $clientSecret, (string) $token);
        } catch (Throwable) {
            return self::FAILED;
        }

        return self::REVOKED;
    }
}
