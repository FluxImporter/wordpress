<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Tests\Support\FakeFile;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;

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

    private static function store(string $material): CredentialStore
    {
        return new CredentialStore(static fn (): SecretBox => SecretBox::fromMaterial($material));
    }
}
