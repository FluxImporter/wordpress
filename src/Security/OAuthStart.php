<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Security;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Sources\Provider\ProviderError;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST flux-importer/v1/oauth/start` and `POST flux-importer/v1/oauth/disconnect` (connectors.md §10.3 step 1,
 * §10.5), with the REST nonce and `manage_options` as every route of the plugin. Both ask for a registered protocol
 * (`PRO_REQUIRED`) and the licence gate first.
 *
 * Start makes a `state`, a PKCE verifier and a tab secret (32 random bytes each, base64url), stores the state record
 * (`OAuthStates`) and answers `{authorizeUrl, state, tabSecret}`. The admin page keeps `{state, tabSecret}` in its
 * tab's `sessionStorage` and sends the whole window to `authorizeUrl`; the provider comes back to `OAuthCallback`.
 *
 * Disconnect deletes the tokens under the credential's lock; for `google` it first revokes the refresh token, or else
 * the access token. The tokens go whatever Google answers, and for a connected sign-in the answer reports the revoke
 * as a delete does (`revoke`: an `OAuthRevoke` result), so the admin can say how to remove an access that wasn't
 * revoked.
 */
final class OAuthStart extends BaseEndpoint
{
    /** WordPress's callback, `admin-post.php?action=…` (connectors.md §10.3, "The redirect URL is per site"). */
    public const ACTION = 'flux_importer_oauth';

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): float|null $now The clock, in seconds.
     */
    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly OAuthTokenStore $tokens,
        private readonly OAuthStates $states,
        ?Closure $now = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function register(): void
    {
        $this->registerRoute('oauth/start', ['methods' => 'POST', 'callback' => [$this, 'startRoute']]);
        $this->registerRoute('oauth/disconnect', ['methods' => 'POST', 'callback' => [$this, 'disconnectRoute']]);
    }

    /**
     * The site's redirect URL, which the admin registers with the provider.
     */
    public static function redirectUri(): string
    {
        return admin_url('admin-post.php?action=' . self::ACTION);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function startRoute(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($this->start(self::nameOf($request), get_current_user_id()));
        } catch (ProviderError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function disconnectRoute(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            $revoke = $this->disconnect(self::nameOf($request));
        } catch (ProviderError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }

        return new WP_REST_Response(['disconnected' => true] + (null === $revoke ? [] : ['revoke' => $revoke]));
    }

    /**
     * Starts a sign-in for the credential `$name` on behalf of `$userId`.
     *
     * @return array{authorizeUrl: string, state: string, tabSecret: string}
     * @throws ProviderError PRO_REQUIRED, the gate's `LICENCE_*`, NOT_FOUND, BAD_CONFIG, CREDENTIAL_MISSING, and
     *                       CREDENTIALS_UNAVAILABLE as a `CredentialError`.
     */
    public function start(string $name, int $userId): array
    {
        $protocol = self::protocol();
        $credential = $this->signIn($name);
        $redirectUri = self::redirectUri();
        if (! self::acceptableRedirect($redirectUri)) {
            throw ProviderError::badConfig('Set the site\'s public URL to an https address to sign in with OAuth');
        }
        $fields = $credential['fields'];
        $state = self::random();
        $verifier = self::random();
        $tabSecret = self::random();
        $challenge = self::challenge($verifier);
        $record = [
            'credential'    => $name,
            'identity'      => CredentialStore::identity($credential['kind'], $fields),
            'verifier'      => $verifier,
            'tabSecretHash' => hash('sha256', $tabSecret),
            'redirectUri'   => $redirectUri,
            'userId'        => $userId,
            'createdAt'     => (int) ($this->now)(),
            'profile'       => $fields['profile'] ?? 'generic',
        ];
        if (isset($fields['shop'])) {
            $record['shop'] = $fields['shop'];
        }
        $authorizeUrl = $protocol->authorizeUrl(
            ['kind' => $credential['kind']] + $fields,
            $redirectUri,
            $state,
            $challenge,
            OAuthTokenSource::requestedScope($fields, $protocol),
        );
        $this->states->create($state, $record);

        return ['authorizeUrl' => $authorizeUrl, 'state' => $state, 'tabSecret' => $tabSecret];
    }

    /**
     * Deletes the credential's sign-in, revoking it first for `google`.
     *
     * @return string|null How a connected sign-in's grant was revoked, as a delete reports it (an `OAuthRevoke`
     *                     result: UNAVAILABLE for a profile with no revoke endpoint), or null when it had none.
     * @throws ProviderError   PRO_REQUIRED, the gate's `LICENCE_*`, NOT_FOUND, CREDENTIAL_MISSING.
     * @throws CredentialError OAUTH_BUSY, CREDENTIALS_UNAVAILABLE.
     */
    public function disconnect(string $name): ?string
    {
        $protocol = self::protocol();
        $credential = $this->signIn($name);

        return $this->tokens->withLock($name, function () use ($protocol, $credential, $name): ?string {
            $stored = $this->tokens->read($name);
            $fields = $credential['fields'];
            $revoke = null;
            if (null !== $stored) {
                // Whatever Google answers, the tokens go (connectors.md §10.5).
                $kind = $credential['kind'];
                $revoke = OAuthRevoke::revocable($kind, $fields)
                    ? OAuthRevoke::attempt($protocol, $kind, $fields, $credential['clientSecret'], $stored)
                    : OAuthRevoke::UNAVAILABLE;
            }
            $this->tokens->delete($name);

            return $revoke;
        });
    }

    /**
     * The registered protocol, after the licence gate.
     *
     * @throws ProviderError PRO_REQUIRED (`ProviderError::proRequired()`), the gate's `LICENCE_*`.
     */
    public static function protocol(): OAuthProtocol
    {
        $protocol = OAuthProtocols::get();
        if (null === $protocol) {
            throw ProviderError::proRequired();
        }
        $protocol->requireLicence();

        return $protocol;
    }

    /**
     * Whether the redirect URL can be registered: `https`, or `http` on `localhost` or `127.0.0.1`.
     */
    public static function acceptableRedirect(string $url): bool
    {
        $parts = wp_parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return 'https' === $scheme || ('http' === $scheme && in_array($host, ['localhost', '127.0.0.1'], true));
    }

    /**
     * @return array{kind: string, fields: array<string, string>, clientSecret: ?string}
     * @throws ProviderError NOT_FOUND, BAD_CONFIG, CREDENTIAL_MISSING; CREDENTIALS_UNAVAILABLE as a `CredentialError`.
     */
    private function signIn(string $name): array
    {
        $info = '' === $name ? null : $this->credentials->info($name);
        if (null === $info) {
            throw new ProviderError('NOT_FOUND', sprintf('Credential "%s" not found', $name), 404);
        }
        if (CredentialStore::OAUTH_CODE !== $info['kind']) {
            throw ProviderError::badConfig(sprintf('Credential "%s" isn\'t an OAuth sign-in', $name));
        }
        $credential = $this->credentials->oauth($name);
        if (null === $credential) {
            throw new ProviderError('CREDENTIAL_MISSING', sprintf(
                'Credential "%s" can\'t be read, as the site\'s keys changed; set it again',
                $name,
            ), 409);
        }

        return $credential;
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private static function nameOf(WP_REST_Request $request): string
    {
        $body = $request->get_json_params();
        $name = is_array($body) ? ($body['credential'] ?? null) : null;

        return is_string($name) ? $name : '';
    }

    /**
     * PKCE's S256 challenge for a verifier (RFC 7636 §4.2): base64url, without padding, of its SHA-256.
     */
    public static function challenge(string $verifier): string
    {
        return self::base64url(hash('sha256', $verifier, true));
    }

    private static function random(): string
    {
        return self::base64url(random_bytes(32));
    }

    private static function base64url(string $bytes): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636's encoding.
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
