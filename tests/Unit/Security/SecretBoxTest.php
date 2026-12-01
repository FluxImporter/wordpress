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
        $salts = ['AUTH_KEY' => 'the site auth key', 'AUTH_SALT' => 'the site auth salt'];
        $constant = $salts + ['FLUX_IMPORTER_ENCRYPTION_KEY' => str_repeat('k', 32)];

        $sealed = SecretBox::fromConstants($salts)->seal('v');

        self::assertSame('v', SecretBox::fromMaterial('the site auth keythe site auth salt')->open($sealed));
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

    /**
     * Salts left as `wp-config-sample.php` has them, or too short to be secret, are no key: WordPress itself treats
     * the placeholder as unset. Its `wp_salt()` fallback lives in the database next to the sealed values, so it is
     * not used either.
     */
    public function test_placeholder_or_short_salts_are_credentials_unavailable(): void
    {
        $real = 'K9#q$wV|r2!mZ@xL7^pT&e4*Yb8%nH3(cJ6)fA1-sD5+gU0=iO';
        $placeholder = 'put your unique phrase here';
        $cases = [
            'both placeholders'          => ['AUTH_KEY' => $placeholder, 'AUTH_SALT' => $placeholder],
            'the key a placeholder'      => ['AUTH_KEY' => $placeholder, 'AUTH_SALT' => $real],
            'the salt a placeholder'     => ['AUTH_KEY' => $real, 'AUTH_SALT' => $placeholder],
            'a translated sample phrase' => ['AUTH_KEY' => 'Füge hier deine Zeichenkette ein', 'AUTH_SALT' => 'Füge hier deine Zeichenkette ein'],
            'too short together'         => ['AUTH_KEY' => 'short key', 'AUTH_SALT' => 'short salt'],
            'the salt missing'           => ['AUTH_KEY' => $real],
        ];
        foreach ($cases as $label => $constants) {
            try {
                SecretBox::fromConstants($constants);
                self::fail('A key was made from ' . $label);
            } catch (CredentialError $e) {
                self::assertSame('CREDENTIALS_UNAVAILABLE', $e->errorCode, $label);
                self::assertSame(500, $e->status, $label);
                self::assertStringContainsString('FLUX_IMPORTER_ENCRYPTION_KEY', $e->getMessage(), $label);
                self::assertStringContainsString('https://api.wordpress.org/secret-key/1.1/salt/', $e->getMessage(), $label);
                self::assertStringNotContainsString($real, $e->getMessage(), $label);
            }
        }

        self::assertInstanceOf(SecretBox::class, SecretBox::fromConstants(['AUTH_KEY' => $real, 'AUTH_SALT' => strrev($real)]));
        self::assertInstanceOf(SecretBox::class, SecretBox::fromConstants([
            'AUTH_KEY'                     => $placeholder,
            'AUTH_SALT'                    => $placeholder,
            'FLUX_IMPORTER_ENCRYPTION_KEY' => str_repeat('k', 32),
        ]), 'the constant is enough on its own');
    }
}
