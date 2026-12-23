<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Api\Endpoints\CredentialsEndpoint;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\OAuthHarness;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * Named credentials, sealed and write-only (spec U4-U7, plan P14, Review Focus 3).
 */
final class CredentialStoreTest extends TestCase
{
    private const KEY_A = 'the first key material, long enough to use';

    private const KEY_B = 'the second key material, after the salts rotated';

    public function test_write_only_never_listed(): void
    {
        $store = self::store(self::KEY_A);
        $store->set('relay-token', 'Bearer s3cr3t-relay-value', 'header', 'Authorization');
        $store->set('sftp-key', "-----BEGIN OPENSSH PRIVATE KEY-----\nk3y-b0dy\n-----END OPENSSH PRIVATE KEY-----", 'secret');

        $list = $store->list();

        self::assertSame([
            ['name' => 'relay-token', 'kind' => 'header', 'header' => 'Authorization'],
            ['name' => 'sftp-key', 'kind' => 'secret'],
        ], $list);
        $everything = json_encode([$list, $GLOBALS['wp_test_options']], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('s3cr3t-relay-value', $everything);
        self::assertStringNotContainsString('k3y-b0dy', $everything);
        self::assertTrue($store->has('relay-token'));
        self::assertSame('Bearer s3cr3t-relay-value', $store->get('relay-token'));
        self::assertSame(
            ['kind' => 'header', 'header' => 'Authorization', 'value' => 'Bearer s3cr3t-relay-value'],
            $store->credential('relay-token'),
        );

        self::assertTrue($store->delete('relay-token'));
        self::assertFalse($store->has('relay-token'));
        self::assertNull($store->get('relay-token'));
        self::assertFalse($store->delete('relay-token'));
    }

    public function test_undecryptable_credential_is_credential_missing(): void
    {
        self::store(self::KEY_A)->set('relay-token', 'Bearer s3cr3t-relay-value', 'header', 'Authorization');

        // The salts rotated: the same option, another key.
        $h = new SourcesHarness(keyMaterial: self::KEY_B);
        try {
            self::assertTrue($h->credentials->has('relay-token'));
            self::assertNull($h->credentials->get('relay-token'));
            self::assertNull($h->credentials->credential('relay-token'));
            self::assertSame(
                [['name' => 'relay-token', 'kind' => 'header', 'header' => 'Authorization', 'needsValue' => true]],
                $h->credentials->list(),
            );

            $h->server->serveFile('https://relay.example.com/v1/sources/p', new FakeFile('x'));
            $id = $h->source('https://relay.example.com/v1/sources/p', 'relay-token');
            try {
                $h->runner->run($id);
                self::fail('The fetch should have failed');
            } catch (ProviderError $e) {
                self::assertSame('CREDENTIAL_MISSING', $e->errorCode);
                self::assertSame(409, $e->httpStatus);
                self::assertStringNotContainsString('s3cr3t', $e->getMessage());
            }
            self::assertSame([], $h->server->requests, 'no request is sent with a garbled header');
            self::assertSame('CREDENTIAL_MISSING', $h->row($id)['lastError']['code'] ?? null);

            // Setting the value again under the new key mends it.
            $h->credentials->set('relay-token', 'Bearer n3w-value', 'header', 'Authorization');
            self::assertSame('Bearer n3w-value', $h->credentials->get('relay-token'));
            self::assertTrue($h->runner->run($id)->done);
            self::assertSame('Bearer n3w-value', $h->server->requests[0]['headers']['authorization'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    public function test_secret_kind_holds_a_pem_key(): void
    {
        $store = self::store(self::KEY_A);
        $pem = "-----BEGIN OPENSSH PRIVATE KEY-----\r\n"
            . implode("\n", str_split(base64_encode(random_bytes(2400)), 70))
            . "\n-----END OPENSSH PRIVATE KEY-----\n";

        $store->set('sftp-key', $pem, 'secret');

        self::assertSame($pem, $store->get('sftp-key'));
        self::assertSame(['kind' => 'secret', 'value' => $pem], $store->credential('sftp-key'));
        try {
            $store->set('sftp-key-as-header', $pem, 'header', 'X-Key');
            self::fail('A header credential took line breaks');
        } catch (CredentialError $e) {
            self::assertSame('invalid_credential', $e->errorCode);
            self::assertStringNotContainsString('PRIVATE KEY', $e->getMessage());
        }
        $store->set('long-secret', str_repeat('é', 65_536), 'secret');
        self::assertSame(65_536, mb_strlen((string) $store->get('long-secret')));
        $this->expectException(CredentialError::class);
        $store->set('too-long', str_repeat('a', 65_537), 'secret');
    }

    public function test_refuses_bad_names_headers_and_values(): void
    {
        $store = self::store(self::KEY_A);
        $bad = [
            ['Upper', 'v', 'header', 'X-Key'],
            ['', 'v', 'header', 'X-Key'],
            [str_repeat('a', 65), 'v', 'header', 'X-Key'],
            ['ok', 'v', 'header', null],
            ['ok', 'v', 'header', 'Bad Header'],
            ['ok', 'v', 'header', 'Cookie'],
            ['ok', 'v', 'header', 'if-none-match'],
            ['ok', '', 'header', 'X-Key'],
            ['ok', "a\nb", 'header', 'X-Key'],
            ['ok', 'é', 'header', 'X-Key'],
            ['ok', str_repeat('a', 4097), 'header', 'X-Key'],
            ['ok', "a\x00b", 'secret', null],
            ['ok', "\xff", 'secret', null],
            ['ok', 'v', 'password', null],
            // PCRE's `$` matches before a final newline; none of these may pass.
            ["relay\n", 'v', 'header', 'X-Key'],
            ['ok', 'v', 'header', "Host\n"],
            ['ok', 'v', 'header', "X-Key\n"],
            ['ok', 'v', 'header', "X-Key\r\n"],
            ['ok', "Bearer x\n", 'header', 'X-Key'],
        ];
        foreach ($bad as [$name, $value, $kind, $header]) {
            try {
                $store->set($name, $value, $kind, $header);
                self::fail(sprintf('Accepted %s / %s', $name, $kind));
            } catch (CredentialError $e) {
                self::assertSame('invalid_credential', $e->errorCode);
                self::assertSame(400, $e->status);
            }
        }
        self::assertSame([], $store->list());
    }

    public function test_an_unusable_key_is_credentials_unavailable(): void
    {
        $store = new CredentialStore(static fn (): SecretBox => SecretBox::fromConstants([
            'FLUX_IMPORTER_ENCRYPTION_KEY' => 'too short',
            'AUTH_KEY'                     => 'a perfectly long auth key for this site',
            'AUTH_SALT'                    => 'and its salt',
        ]));

        try {
            $store->set('x', 'v', 'header', 'X-Key');
            self::fail('A short key was used');
        } catch (CredentialError $e) {
            self::assertSame('CREDENTIALS_UNAVAILABLE', $e->errorCode);
            self::assertSame(500, $e->status);
        }
    }

    public function test_placeholder_salts_are_credentials_unavailable_and_say_how_to_fix_it(): void
    {
        $store = new CredentialStore(static fn (): SecretBox => SecretBox::fromConstants([
            'AUTH_KEY'  => 'put your unique phrase here',
            'AUTH_SALT' => 'put your unique phrase here',
        ]));

        try {
            $store->set('relay', 'Bearer t0ken', 'header', 'Authorization');
            self::fail('The sample salts were used as a key');
        } catch (CredentialError $e) {
            self::assertSame('CREDENTIALS_UNAVAILABLE', $e->errorCode);
            self::assertStringContainsString('FLUX_IMPORTER_ENCRYPTION_KEY', $e->getMessage());
            self::assertStringNotContainsString('t0ken', $e->getMessage());
        }
        self::assertSame([], $store->list());
    }

    public function test_oauth_credentials_round_trip_export_and_list_without_secrets(): void
    {
        $h = new OAuthHarness();
        try {
            $inputs = [
                'example-api'   => [
                    'kind'         => 'oauth2-code',
                    'fields'       => [
                        'profile'      => 'generic',
                        'tokenUrl'     => 'https://auth.example.com/oauth/token',
                        'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
                        'clientId'     => 'flux-fixture-client',
                        'scope'        => 'catalog.read offline_access',
                        'clientAuth'   => 'basic',
                    ],
                    'clientSecret' => 'test-client-secret-not-real',
                ],
                'shopify-store' => [
                    'kind'         => 'oauth2-client',
                    'fields'       => [
                        'profile'    => 'shopify',
                        'shop'       => 'flux-fixture.myshopify.com',
                        'clientId'   => 'test-shopify-client-id-not-real',
                        'clientAuth' => 'post',
                    ],
                    'clientSecret' => 'test-shopify-client-secret-not-real',
                ],
            ];
            foreach ($inputs as $name => $input) {
                $h->credentials->setOAuth($name, $input['kind'], $input['fields'], $input['clientSecret']);
            }
            $h->connect('example-api', ['accessToken' => 'test-access-token-1-not-real', 'refreshToken' => 'test-refresh-token-1-not-real', 'expiresAt' => 1_796_130_000, 'scope' => 'catalog.read']);

            foreach ($inputs as $name => $input) {
                unset($input['clientSecret']);
                self::assertSame(
                    json_encode($input, JSON_THROW_ON_ERROR),
                    json_encode($h->credentials->info($name), JSON_THROW_ON_ERROR),
                );
            }
            $list = $h->credentials->list();
            self::assertSame(['example-api', 'shopify-store'], array_column($list, 'name'));
            self::assertTrue($list[0]['connected']);
            self::assertSame('catalog.read', $list[0]['scope']);
            self::assertSame(gmdate('Y-m-d\TH:i:s\Z', 1_796_130_000), $list[0]['expiresAt']);
            self::assertArrayNotHasKey('connected', $list[1], 'client credentials have no sign-in to show');
            $json = (string) wp_json_encode($list);
            foreach (['test-client-secret-not-real', 'test-shopify-client-secret-not-real', 'test-access-token-1-not-real', 'test-refresh-token-1-not-real'] as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
        } finally {
            $h->cleanup();
        }
    }

    public function test_identity_change_deletes_tokens_and_secret_change_keeps_them(): void
    {
        $h = new OAuthHarness();
        try {
            $h->signIn('api');
            $h->connect('api', ['accessToken' => 'test-access-token-1-not-real']);

            $h->credentials->setOAuth('api', 'oauth2-code', [
                'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
                'tokenUrl'     => 'https://auth.example.com/oauth/token',
                'clientId'     => 'flux-fixture-client',
                'scope'        => 'catalog.read',
            ], 'test-rotated-client-secret-not-real');
            self::assertSame('test-access-token-1-not-real', $h->tokens->read('api')['accessToken'] ?? null);
            self::assertSame('test-rotated-client-secret-not-real', $h->credentials->oauth('api')['clientSecret'] ?? null);

            // A blank secret keeps the stored one; the ID is part of the identity.
            $h->credentials->setOAuth('api', 'oauth2-code', [
                'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
                'tokenUrl'     => 'https://auth.example.com/oauth/token',
                'clientId'     => 'another-fixture-client',
                'scope'        => 'catalog.read',
            ], null);
            self::assertNull($h->tokens->read('api'));
            self::assertSame('test-rotated-client-secret-not-real', $h->credentials->oauth('api')['clientSecret'] ?? null);

            $h->connect('api', ['accessToken' => 'test-access-token-2-not-real']);
            $h->credentials->delete('api');
            self::assertNull($h->tokens->read('api'));
            self::assertSame([], $h->db->names(OAuthTokenStore::OPTION_PREFIX), 'no token or lock row is left');
        } finally {
            $h->cleanup();
        }
    }

    public function test_tokens_live_in_their_own_sealed_option_not_in_credentials(): void
    {
        $h = new OAuthHarness();
        try {
            $h->signIn('api');
            $h->connect('api', ['accessToken' => 'test-access-token-1-not-real', 'refreshToken' => 'test-refresh-token-1-not-real']);

            $credentials = (string) $h->db->raw(CredentialStore::OPTION);
            self::assertStringNotContainsString('accessToken', $credentials);
            self::assertStringNotContainsString('test-access-token-1-not-real', $credentials);
            $raw = (string) $h->db->raw(OAuthTokenStore::optionName('api'));
            self::assertStringStartsWith('fx1:', $raw);
            self::assertStringNotContainsString('test-access-token-1-not-real', $raw);
            self::assertStringNotContainsString('test-refresh-token-1-not-real', $raw);
            self::assertSame('test-access-token-1-not-real', $h->tokens->read('api')['accessToken'] ?? null);

            // Rotated salts: the tokens read as none.
            $other = new OAuthTokenStore($h->db, static fn (): SecretBox => SecretBox::fromMaterial('other key material, at least 32 characters'));
            self::assertNull($other->read('api'));
        } finally {
            $h->cleanup();
        }
    }

    public function test_credential_save_during_refresh_waits_then_says_try_again(): void
    {
        $h = new OAuthHarness();
        try {
            $h->signIn('api');
            $held = $h->tokens->tryLock('api');
            self::assertNotNull($held, 'a refresh holds the lock');
            $start = $h->clock->now;
            $endpoint = new CredentialsEndpoint($h->credentials, new SourceRepository($h->db));
            $request = new WP_REST_Request('PUT');
            $request->set_url_params(['name' => 'api']);
            foreach (['kind' => 'oauth2-code', 'fields' => ['authorizeUrl' => 'https://auth.example.com/oauth/authorize', 'tokenUrl' => 'https://auth.example.com/oauth/token', 'clientId' => 'edited-client']] as $key => $value) {
                $request->set_param($key, $value);
            }

            $answer = $endpoint->set($request);

            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertStringContainsString('try again', $answer->get_error_message());
            self::assertGreaterThanOrEqual(30.0, $h->clock->now - $start, 'it waited 30 s');
            self::assertLessThan(31.0, $h->clock->now - $start);
            self::assertSame('flux-fixture-client', $h->credentials->info('api')['fields']['clientId'] ?? null, 'nothing saved');

            // Once the refresh is done, the save goes through.
            $h->tokens->release('api', $held['token']);
            self::assertNotInstanceOf(WP_Error::class, $endpoint->set($request));
            self::assertSame('edited-client', $h->credentials->info('api')['fields']['clientId'] ?? null);
        } finally {
            $h->cleanup();
        }
    }

    public function test_oauth_fields_are_checked_per_profile(): void
    {
        $bad = [
            ['oauth2-client', ['clientId' => 'c'], 's', 'tokenUrl'],
            ['oauth2-client', ['profile' => 'google', 'clientId' => 'c'], 's', 'profile'],
            ['oauth2-code', ['profile' => 'shopify', 'shop' => 'Not A Shop', 'clientId' => 'c'], 's', 'shop'],
            ['oauth2-code', ['profile' => 'google', 'clientId' => 'c'], null, 'client secret'],
            ['oauth2-code', ['profile' => 'google', 'clientId' => 'c', 'tokenUrl' => 'https://x.example'], 's', 'tokenUrl'],
            ['oauth2-client', ['tokenUrl' => 'https://a.example/t', 'clientId' => 'c'], null, 'client secret'],
            ['oauth2-code', ['tokenUrl' => 'https://a.example/t', 'authorizeUrl' => 'https://a.example/a', 'clientId' => 'c', 'clientAuth' => 'basic'], null, 'clientAuth'],
            ['oauth2-client', ['tokenUrl' => 'https://a.example/t', 'clientId' => 'c', 'unknown' => 'x'], 's', 'unknown'],
        ];
        $store = self::store(self::KEY_A);
        foreach ($bad as [$kind, $fields, $secret, $named]) {
            try {
                $store->setOAuth('x', $kind, $fields, $secret);
                self::fail('Accepted ' . json_encode($fields));
            } catch (CredentialError $e) {
                self::assertSame('invalid_credential', $e->errorCode);
                self::assertStringContainsString($named, $e->getMessage());
            }
        }
        // A public client with PKCE only, and a shop lower-cased.
        $store->setOAuth('public', 'oauth2-code', ['tokenUrl' => 'https://a.example/t', 'authorizeUrl' => 'https://a.example/a', 'clientId' => 'c'], null);
        self::assertSame('none', $store->info('public')['fields']['clientAuth'] ?? null);
        $store->setOAuth('shop', 'oauth2-code', ['profile' => 'shopify', 'shop' => 'Flux-Fixture.myshopify.com', 'clientId' => 'c'], 's');
        self::assertSame('flux-fixture.myshopify.com', $store->info('shop')['fields']['shop'] ?? null);
    }

    private static function store(string $material): CredentialStore
    {
        return new CredentialStore(static fn (): SecretBox => SecretBox::fromMaterial($material));
    }
}
