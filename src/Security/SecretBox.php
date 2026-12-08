<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Security;

use SodiumException;

/**
 * Seals and opens secrets with sodium `crypto_secretbox` (XSalsa20-Poly1305), a random nonce per value (plan P14,
 * spec U5). A sealed value is `fx1:` and the base64 of the nonce followed by the box.
 *
 * The key is HKDF-SHA256 of `FLUX_IMPORTER_ENCRYPTION_KEY` when it is defined, else of `AUTH_KEY . AUTH_SALT`. Rotating
 * the salts or changing the constant makes every sealed value unreadable: `open()` then answers null, and the
 * credential has to be set again.
 *
 * Salts that are no secret are no key: missing, still `wp-config-sample.php`'s phrase, the same value twice (the
 * sample in any language), or shorter than 32 bytes together. WordPress treats such salts as unset and `wp_salt()`
 * falls back to random ones stored in the database; those sit next to the sealed values, so they are not used here.
 */
final class SecretBox
{
    public const INFO = 'flux-importer-secrets-v1';

    /** The shortest `FLUX_IMPORTER_ENCRYPTION_KEY` taken. */
    public const MIN_KEY_LENGTH = 32;

    /** `wp-config-sample.php`'s placeholder for every key and salt. */
    public const SAMPLE_PHRASE = 'put your unique phrase here';

    /** How to give the site a usable key, for the error. */
    public const HOW_TO_FIX = 'define FLUX_IMPORTER_ENCRYPTION_KEY in wp-config.php as at least 32 random characters, '
        . 'or replace AUTH_KEY and AUTH_SALT there with salts generated at '
        . 'https://api.wordpress.org/secret-key/1.1/salt/';

    private const PREFIX = 'fx1:';

    private function __construct(private readonly string $key)
    {
    }

    public static function fromMaterial(string $material): self
    {
        return new self(hash_hkdf('sha256', $material, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::INFO));
    }

    /**
     * The site's box, from `wp-config.php`'s constants.
     *
     * @throws CredentialError CREDENTIALS_UNAVAILABLE without a usable key.
     */
    public static function fromWordPress(): self
    {
        $constants = [];
        foreach (['FLUX_IMPORTER_ENCRYPTION_KEY', 'AUTH_KEY', 'AUTH_SALT'] as $name) {
            if (defined($name)) {
                $constants[$name] = constant($name);
            }
        }

        return self::fromConstants($constants);
    }

    /**
     * @param  array<string, mixed> $constants The defined ones among `FLUX_IMPORTER_ENCRYPTION_KEY`, `AUTH_KEY` and
     *                                         `AUTH_SALT`.
     * @throws CredentialError CREDENTIALS_UNAVAILABLE without a usable key.
     */
    public static function fromConstants(array $constants): self
    {
        if (! function_exists('sodium_crypto_secretbox')) {
            throw CredentialError::unavailable('sodium is missing');
        }
        if (array_key_exists('FLUX_IMPORTER_ENCRYPTION_KEY', $constants)) {
            $key = $constants['FLUX_IMPORTER_ENCRYPTION_KEY'];
            if (! is_string($key) || strlen($key) < self::MIN_KEY_LENGTH) {
                throw CredentialError::unavailable(sprintf(
                    'FLUX_IMPORTER_ENCRYPTION_KEY must be at least %d random characters',
                    self::MIN_KEY_LENGTH,
                ));
            }
            return self::fromMaterial($key);
        }
        $key = $constants['AUTH_KEY'] ?? null;
        $salt = $constants['AUTH_SALT'] ?? null;
        if (
            ! is_string($key) || ! is_string($salt) || $key === $salt
            || self::SAMPLE_PHRASE === trim($key) || self::SAMPLE_PHRASE === trim($salt)
            || strlen($key . $salt) < self::MIN_KEY_LENGTH
        ) {
            throw CredentialError::unavailable(
                'the site\'s AUTH_KEY and AUTH_SALT are missing, the sample phrase or too short to be a key; '
                . self::HOW_TO_FIX,
            );
        }

        return self::fromMaterial($key . $salt);
    }

    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $box = sodium_crypto_secretbox($plain, $nonce, $this->key);

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- stores ciphertext as text.
        return self::PREFIX . base64_encode($nonce . $box);
    }

    /**
     * The value, or null when `$sealed` wasn't sealed with this key (or isn't a sealed value).
     */
    public function open(string $sealed): ?string
    {
        if (! str_starts_with($sealed, self::PREFIX)) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads stored ciphertext.
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if (false === $raw || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            );
        } catch (SodiumException) {
            return null;
        }

        return false === $plain ? null : $plain;
    }
}
