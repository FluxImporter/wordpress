<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthStart;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Storage\Repositories\SourceRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/credentials` (spec U4-U6; EmDash `credentials/*`, `plugin/routes.ts:822-847`): list, set and
 * delete named credentials. Write-only: no answer carries a value. The list adds how many sources use each, and
 * `needsValue` when a stored value can no longer be decrypted.
 *
 * Deleting a credential a source still uses is refused with `credential_in_use` (409) naming those sources, unless
 * the request sets `force`: the Sources tab names them first and then sends `force`, as EmDash's dialog warns before
 * its delete. Their fetches fail with CREDENTIAL_MISSING until the credential is set again.
 *
 * OAuth (connectors.md §10.2, Wave 5): `{kind: "oauth2-client" | "oauth2-code", fields, clientSecret?}` saves an OAuth
 * credential while a protocol is registered (else `PRO_REQUIRED`); a blank `clientSecret` keeps the stored one. The
 * token URL goes through the URL guard when saved. The list then adds `oauth: {profiles, redirectUri}`, which the
 * Credentials dialog reads to offer the two kinds.
 */
final class CredentialsEndpoint extends BaseEndpoint
{
    public const BODY_MAX_BYTES = 262144;

    public function __construct(
        private readonly CredentialStore $credentials,
        private readonly SourceRepository $sources,
        private readonly ?UrlGuard $guard = null
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('credentials', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $name = 'credentials/(?P<name>[^/]+)';
        $this->registerRoute($name, ['methods' => 'PUT, POST', 'callback' => [$this, 'set']]);
        $this->registerRoute($name, ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
    }

    public function list(): WP_REST_Response
    {
        $users = $this->users();
        $items = array_map(
            static fn (array $info): array => $info + ['sources' => count($users[$info['name']] ?? [])],
            $this->credentials->list(),
        );

        $out = ['items' => $items, 'hasMore' => false, 'total' => count($items)];
        $protocol = OAuthProtocols::get();
        if (null !== $protocol) {
            $out['oauth'] = ['profiles' => $protocol->profiles(), 'redirectUri' => OAuthStart::redirectUri()];
        }

        return new WP_REST_Response($out);
    }

    /**
     * Adds or replaces a credential: `{header, value}` (a header credential), `{kind: "secret", value}`, or an OAuth
     * credential (see the class).
     */
    public function set(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $raw = (string) $request->get_body();
        if (strlen($raw) > self::BODY_MAX_BYTES) {
            return $this->error('credential_too_large', sprintf(
                'The request is %d bytes; at most %d are allowed',
                strlen($raw),
                self::BODY_MAX_BYTES,
            ), 413);
        }
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : [];
        $name = $this->routeParam($request, 'name');
        $kind = $body['kind'] ?? CredentialStore::HEADER;
        if (in_array($kind, CredentialStore::OAUTH_KINDS, true)) {
            return $this->setOAuth($name, (string) $kind, $body);
        }
        $value = $body['value'] ?? null;
        $header = $body['header'] ?? null;
        if (! is_string($kind) || ! is_string($value) || (null !== $header && ! is_string($header))) {
            return $this->error(
                'invalid_credential',
                'A credential is {header, value} or {kind: "secret", value}',
                400,
            );
        }
        try {
            $header = CredentialStore::HEADER === $kind ? $header : null;
            $revoked = $this->credentials->set($name, $value, $kind, $header);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }

        return new WP_REST_Response(
            ['name' => $name] + (array) $this->credentials->info($name) + self::revokeOf($revoked),
        );
    }

    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $name = $this->routeParam($request, 'name');
        if (! $this->credentials->has($name)) {
            return $this->error('credential_not_found', sprintf('Credential "%s" not found', $name), 404);
        }
        $users = $this->users()[$name] ?? [];
        $force = $request->get_param('force');
        if ([] !== $users && ! rest_sanitize_boolean(is_scalar($force) ? (string) $force : '')) {
            return $this->error('credential_in_use', sprintf(
                'Sources use this credential: %s. Their fetches fail until it is set again; send force to delete it',
                implode(', ', $users),
            ), 409, ['sources' => $users]);
        }
        $revoked = null;
        try {
            $this->credentials->delete($name, $revoked);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }

        return new WP_REST_Response(['deleted' => true] + self::revokeOf($revoked));
    }

    /**
     * `revoke` in an answer, when a connected sign-in's grant was dropped: `revoked`, `failed` or `unavailable` (a
     * profile with no revoke endpoint, no Pro, no licence, or no usable key; connectors.md §10.5). The admin's notice
     * names a grant that may still be valid.
     *
     * @return array{revoke?: string}
     */
    private static function revokeOf(?string $revoked): array
    {
        return null === $revoked ? [] : ['revoke' => $revoked];
    }

    /**
     * @param string               $name The credential's name.
     * @param string               $kind `oauth2-client` or `oauth2-code`.
     * @param array<string, mixed> $body The request's body.
     */
    private function setOAuth(string $name, string $kind, array $body): WP_REST_Response|WP_Error
    {
        $protocol = OAuthProtocols::get();
        if (null === $protocol) {
            $e = ProviderError::proRequired();
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $fields = $body['fields'] ?? null;
        $secret = $body['clientSecret'] ?? null;
        if (! is_array($fields) || (null !== $secret && ! is_string($secret))) {
            return $this->error(
                'invalid_credential',
                'An OAuth credential is {kind, fields, clientSecret?}',
                400,
            );
        }
        $profile = is_string($fields['profile'] ?? null) ? $fields['profile'] : 'generic';
        if (! in_array($profile, $protocol->profiles()[$kind] ?? [], true)) {
            return $this->error('invalid_credential', sprintf(
                'Flux Importer Pro offers no %s profile for %s',
                $profile,
                $kind,
            ), 400);
        }
        try {
            foreach (['tokenUrl', 'authorizeUrl'] as $key) {
                if (is_string($fields[$key] ?? null) && '' !== trim($fields[$key])) {
                    $fields[$key] = $this->checkedUrl(trim($fields[$key]), 'tokenUrl' === $key);
                }
            }
            $revoked = $this->credentials->setOAuth($name, $kind, $fields, '' === $secret ? null : $secret);
        } catch (ProviderError $e) {
            return $this->error('BAD_CONFIG', $e->getMessage(), 400);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }

        return new WP_REST_Response(
            ['name' => $name] + (array) $this->credentials->info($name) + self::revokeOf($revoked),
        );
    }

    /**
     * An OAuth URL as stored: `https` (`http` for localhost on a development site), and for the token URL, which the
     * site fetches, the URL guard's check (connectors.md §10.2). The authorisation URL only opens in the browser.
     *
     * @throws ProviderError URL_BLOCKED.
     */
    private function checkedUrl(string $url, bool $fetched): string
    {
        $guard = $this->guard ?? UrlGuard::forSite();
        $parsed = UrlGuard::parse($url);
        // connectors.md §10.2: `http` only for `localhost` or `127.0.0.1`, on a site that allows private networks.
        $local = in_array(strtolower($parsed['host']), ['localhost', '127.0.0.1'], true);
        if ('https' !== $parsed['scheme'] && ! ($local && $guard->allowsPrivateNetwork())) {
            throw ProviderError::blocked('OAuth URLs must be https (http only for localhost on a development site)');
        }

        return $fetched ? $guard->checkWithoutDns($url) : $parsed['url'];
    }

    /**
     * The names of the sources that use each credential: a URL source's `credential`, a provider's source's
     * `config.credentials` (EmDash `credentialsOf`).
     *
     * @return array<string, list<string>>
     */
    private function users(): array
    {
        $users = [];
        foreach ($this->sources->all() as $row) {
            $names = is_string($row['credential']) ? [$row['credential']] : [];
            $map = $row['config']['credentials'] ?? null;
            foreach (is_array($map) ? $map : [] as $name) {
                $names[] = (string) $name;
            }
            foreach (array_unique($names) as $name) {
                $users[$name][] = (string) $row['name'];
            }
        }

        return $users;
    }
}
