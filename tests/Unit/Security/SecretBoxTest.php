<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Security\CredentialError;
use FluxImporter\Security\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * Sealing secrets (plan P14, spec U5).
 */
final class SecretBoxTest extends TestCase
{
    public function test_seals_and_opens_with_a_fresh_nonce_each_time(): void
    {
        $box = SecretBox::fromMaterial('material that is long enough to derive a key');

        $a = $box->seal('Bearer t0ken');
        $b = $box->seal('Bearer t0ken');

        self::assertStringStartsWith('fx1:', $a);
        self::assertNotSame($a, $b);
        self::assertStringNotContainsString('t0ken', $a);
        self::assertSame('Bearer t0ken', $box->open($a));
        self::assertSame('Bearer t0ken', $box->open($b));
    }

    public function test_another_key_or_a_changed_value_opens_to_null(): void
    {
        $sealed = SecretBox::fromMaterial('the first material, long enough')->seal('secret');
        $other = SecretBox::fromMaterial('the second material, long enough');

        self::assertNull($other->open($sealed));
        $raw = (string) base64_decode(substr($sealed, 4), true);
        $raw[30] = chr(ord($raw[30]) ^ 1);
        self::assertNull(SecretBox::fromMaterial('the first material, long enough')->open('fx1:' . base64_encode($raw)));
        self::assertNull($other->open('plain text'));
        self::assertNull($other->open('fx1:not base64!'));
        self::assertNull($other->open('fx1:' . base64_encode('short')));
    }

    public function test_the_key_comes_from_the_constant_or_the_salts(): void
    {
        $salts = ['AUTH_KEY' => 'site auth key', 'AUTH_SALT' => 'site auth salt'];
        $constant = $salts + ['FLUX_IMPORTER_ENCRYPTION_KEY' => str_repeat('k', 32)];

        $sealed = SecretBox::fromConstants($salts)->seal('v');

        self::assertSame('v', SecretBox::fromMaterial('site auth keysite auth salt')->open($sealed));
        self::assertNull(SecretBox::fromConstants($constant)->open($sealed), 'the constant wins over the salts');
        self::assertSame('v', SecretBox::fromConstants($constant)->open(
            SecretBox::fromMaterial(str_repeat('k', 32))->seal('v'),
        ));
    }

    public function test_no_usable_key_is_credentials_unavailable(): void
    {
        foreach ([[], ['FLUX_IMPORTER_ENCRYPTION_KEY' => str_repeat('k', 31)], ['AUTH_KEY' => '', 'AUTH_SALT' => '']] as $c) {
            try {
                SecretBox::fromConstants($c);
                self::fail('A key was made from ' . json_encode($c));
            } catch (CredentialError $e) {
                self::assertSame('CREDENTIALS_UNAVAILABLE', $e->errorCode);
                self::assertSame(500, $e->status);
            }
        }
    }
}
