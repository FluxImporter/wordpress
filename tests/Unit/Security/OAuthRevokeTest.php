<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Api\Endpoints\CredentialsEndpoint;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthRevoke;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Revoking a connected sign-in's grant before it is deleted or its identity changes, best-effort, on a profile that
 * has revocation (connectors.md §10.4).
 */
final class OAuthRevokeTest extends TestCase
{
    private const FIELDS = ['profile' => 'google', 'clientId' => 'test-google-client-not-real'];

    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = new OAuthHarness();
        $this->h->credentials->setOAuth('sheets', CredentialStore::OAUTH_CODE, self::FIELDS, 'test-google-secret-not-real');
        $this->h->connect('sheets', [
            'accessToken'  => 'test-google-access-not-real',
            'refreshToken' => 'test-google-refresh-not-real',
        ]);
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_deleting_a_connected_sign_in_revokes_it_first(): void
    {
        $this->h->protocol->onRevoke = function (): void {
            self::assertNotNull($this->h->tokens->read('sheets'), 'revoked before the tokens go');
            self::assertNull($this->h->tokens->tryLock('sheets'), 'under the credential\'s lock');
        };
        $revoked = null;

        self::assertTrue($this->h->credentials->delete('sheets', $revoked));

        self::assertSame(OAuthRevoke::REVOKED, $revoked);
        self::assertSame(1, $this->h->protocol->calls['revoke']);
        self::assertSame('test-google-refresh-not-real', $this->h->protocol->revoked[0]['token'] ?? null);
        self::assertSame('test-google-secret-not-real', $this->h->protocol->revoked[0]['clientSecret'] ?? 'unset');
        self::assertFalse($this->h->credentials->has('sheets'));
        self::assertNull($this->h->tokens->read('sheets'));
    }

    public function test_changing_a_connected_sign_ins_identity_revokes_it_first(): void
    {
        $revoked = $this->h->credentials->setOAuth(
            'sheets',
            CredentialStore::OAUTH_CODE,
            ['profile' => 'google', 'clientId' => 'another-google-client-not-real'],
            null,
        );

        self::assertSame(OAuthRevoke::REVOKED, $revoked);
        self::assertSame('test-google-refresh-not-real', $this->h->protocol->revoked[0]['token'] ?? null);
        self::assertSame('google', $this->h->protocol->revoked[0]['credential']['profile'] ?? null);
        self::assertSame('test-google-client-not-real', $this->h->protocol->revoked[0]['credential']['clientId'] ?? null, 'the old grant');
        self::assertNull($this->h->tokens->read('sheets'));

        // An edit that keeps the identity, or a credential with no sign-in, revokes nothing.
        $this->h->connect('sheets', ['accessToken' => 'test-google-access-not-real']);
        self::assertNull($this->h->credentials->setOAuth('sheets', CredentialStore::OAUTH_CODE, ['profile' => 'google', 'clientId' => 'another-google-client-not-real'], 'test-new-secret-not-real'));
        $this->h->tokens->delete('sheets');
        $none = 'unset';
        self::assertTrue($this->h->credentials->delete('sheets', $none));
        self::assertNull($none);
        self::assertSame(1, $this->h->protocol->calls['revoke']);
    }

    public function test_a_failing_revoke_still_deletes_and_is_reported(): void
    {
        $this->h->protocol->onRevoke = static function (): void {
            throw new ProviderError('CONNECT_FAILED', 'oauth2.googleapis.com answered HTTP 503');
        };

        $answer = $this->endpoint()->delete($this->request('DELETE'));

        self::assertInstanceOf(WP_REST_Response::class, $answer);
        self::assertSame(['deleted' => true, 'revoke' => OAuthRevoke::FAILED], $answer->get_data());
        self::assertFalse($this->h->credentials->has('sheets'));
        self::assertNull($this->h->tokens->read('sheets'));
    }

    public function test_without_the_protocol_the_delete_goes_ahead_unrevoked(): void
    {
        OAuthProtocols::clear();

        $answer = $this->endpoint()->delete($this->request('DELETE'));

        self::assertInstanceOf(WP_REST_Response::class, $answer);
        self::assertSame(['deleted' => true, 'revoke' => OAuthRevoke::UNAVAILABLE], $answer->get_data());
        self::assertSame(0, $this->h->protocol->calls['revoke']);
        self::assertFalse($this->h->credentials->has('sheets'));
        self::assertNull($this->h->tokens->read('sheets'));
    }

    public function test_a_licence_gate_that_refuses_is_unavailable(): void
    {
        $this->h->protocol->gate = static function (): void {
            throw new ProviderError('LICENCE_EXPIRED', 'The licence expired', 402);
        };
        $revoked = null;

        $this->h->credentials->delete('sheets', $revoked);

        self::assertSame(OAuthRevoke::UNAVAILABLE, $revoked);
        self::assertSame(0, $this->h->protocol->calls['revoke']);
        self::assertNull($this->h->tokens->read('sheets'));
    }

    public function test_a_sign_in_with_no_revoke_endpoint_is_unsupported_on_delete_and_identity_change(): void
    {
        $this->h->signIn('api');
        $this->h->connect('api', ['accessToken' => 'test-access-not-real', 'refreshToken' => 'test-refresh-not-real']);

        // An identity change drops the grant without revoking it: the answer says so.
        $edited = $this->h->credentials->setOAuth('api', CredentialStore::OAUTH_CODE, [
            'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
            'tokenUrl'     => 'https://auth.example.com/oauth/token',
            'clientId'     => 'another-client-not-real',
        ], null);
        self::assertSame(OAuthRevoke::UNSUPPORTED, $edited);
        self::assertNull($this->h->tokens->read('api'));

        // A same-identity edit (a new client secret) keeps the grant and says nothing.
        $this->h->connect('api', ['accessToken' => 'test-access-not-real']);
        self::assertNull($this->h->credentials->setOAuth('api', CredentialStore::OAUTH_CODE, [
            'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
            'tokenUrl'     => 'https://auth.example.com/oauth/token',
            'clientId'     => 'another-client-not-real',
        ], 'test-new-secret-not-real'));

        $revoked = 'unset';
        self::assertTrue($this->h->credentials->delete('api', $revoked));
        self::assertSame(OAuthRevoke::UNSUPPORTED, $revoked);
        self::assertSame(0, $this->h->protocol->calls['revoke']);
    }

    public function test_a_site_with_no_usable_key_still_deletes_a_connected_sign_in(): void
    {
        // The salts changed, or sodium went: nothing sealed can be opened.
        $noKey = static function (): SecretBox {
            throw new CredentialError('CREDENTIALS_UNAVAILABLE', 'The site has no usable encryption key', 500);
        };
        $tokens = new OAuthTokenStore($this->h->db, $noKey, $this->h->clock->reader(), static function (): void {
        });
        $credentials = new CredentialStore($noKey, $tokens);
        $revoked = null;

        self::assertTrue($credentials->delete('sheets', $revoked));

        self::assertSame(OAuthRevoke::UNAVAILABLE, $revoked);
        self::assertSame(0, $this->h->protocol->calls['revoke']);
        self::assertFalse($credentials->has('sheets'));
        self::assertFalse($tokens->has('sheets'), 'the sealed tokens are deleted too');
    }

    private function endpoint(): CredentialsEndpoint
    {
        return new CredentialsEndpoint($this->h->credentials, new SourceRepository($this->h->db), new UrlGuard(false));
    }

    private function request(string $method): WP_REST_Request
    {
        $request = new WP_REST_Request($method, '/flux-importer/v1/credentials/sheets');
        $request->set_url_params(['name' => 'sheets']);

        return $request;
    }
}
