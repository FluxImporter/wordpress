<?php

declare(strict_types=1);

namespace FluxImporter\Security;

use RuntimeException;

/**
 * A credential that can't be stored: `invalid_credential` (400), or `CREDENTIALS_UNAVAILABLE` (500) when there is no
 * usable key. The message never quotes the value.
 */
final class CredentialError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self('invalid_credential', $message, 400);
    }

    public static function unavailable(string $message): self
    {
        return new self('CREDENTIALS_UNAVAILABLE', 'Credentials are unavailable: ' . $message, 500);
    }
}
