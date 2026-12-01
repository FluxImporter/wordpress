<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

/**
 * The real-cron endpoint's token (spec C14): 32 random bytes as 64 hex characters, returned once by `create()` and
 * stored only as its SHA-256, which `verify()` compares in constant time.
 */
final class CronToken
{
    public const OPTION = 'flux_importer_cron_token';

    public const HEADER = 'X-Flux-Cron-Token';

    /**
     * Makes a new token, replacing any before it, and returns it. It is never stored nor shown again.
     */
    public function create(): string
    {
        $token = bin2hex(random_bytes(32));
        update_option(self::OPTION, hash('sha256', $token), false);

        return $token;
    }

    public function exists(): bool
    {
        return is_string($this->stored());
    }

    /**
     * Whether `$given` is the token. False when no token is set.
     */
    public function verify(?string $given): bool
    {
        $stored = $this->stored();
        if (null === $stored || null === $given || '' === $given) {
            return false;
        }

        return hash_equals($stored, hash('sha256', $given));
    }

    public function revoke(): void
    {
        delete_option(self::OPTION);
    }

    private function stored(): ?string
    {
        $stored = get_option(self::OPTION);

        return is_string($stored) && 1 === preg_match('/^[0-9a-f]{64}$/D', $stored) ? $stored : null;
    }
}
