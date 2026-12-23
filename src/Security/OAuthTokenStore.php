<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
// The tokens and the lock are options rows written and read by their own statements: the options API would cache
// them, and a persistent object cache could then serve a stale copy (connectors.md §10.4).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

namespace FluxImporter\Security;

use Closure;
use FluxImporter\Schedules\OptionLock;
use FluxImporter\Sources\Provider\ProviderError;
use wpdb;

/**
 * OAuth token state (connectors.md §10.4): one option per credential, `flux_importer_oauth_<sha256(name)>`, holding
 * `SecretBox::seal(json)`, autoload off.
 *
 * - It is written only while holding that credential's lock (`flux_importer_oauth_lock_<sha256(name)>`, an
 *   `OptionLock` with a 90 s TTL and no renewal), by `INSERT … ON DUPLICATE KEY UPDATE` on the options table, then
 *   `wp_cache_delete`.
 * - It is read with direct SQL, as `OptionLock` reads, so a persistent object cache can't serve a stale copy; the
 *   identity a write compares is read past the cache in the same way.
 * - A write retries until it lands, until the credential's identity no longer matches (which drops the tokens), or
 *   until its deadline, 10 s before the lock expires: past it, `CONNECT_FAILED`.
 *
 * The state is `{accessToken, refreshToken?, expiresAt?, refreshExpiresAt?, scope?, connectedAt?, connectedBy?,
 * needsReconnect?}`, its times Unix epoch seconds. Tokens that no longer open (rotated salts) read as none.
 */
final class OAuthTokenStore
{
    public const OPTION_PREFIX = 'flux_importer_oauth_';

    public const LOCK_PREFIX = 'flux_importer_oauth_lock_';

    /** The lock's life, with no renewal (`OAUTH_LOCK_MS`). */
    public const LOCK_SECONDS = 90;

    /** A write gives up this long before the lock expires (`OAUTH_WRITE_MARGIN_MS`). */
    public const WRITE_MARGIN_SECONDS = 10;

    /** How long a credential save or a completion waits for the lock. */
    public const WAIT_SECONDS = 30.0;

    /** How often a waiter tries the lock again, and a lost write is tried again. */
    public const POLL_SECONDS = 0.5;

    public const BUSY_MESSAGE = 'A sign-in is being refreshed; try again in a moment';

    /** @var Closure(): float */
    private readonly Closure $now;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    private ?SecretBox $opened = null;

    /**
     * @param Closure(): SecretBox      $box   Builds the box when tokens are first sealed or opened.
     * @param Closure(): float|null     $now   The clock, in seconds.
     * @param Closure(float): void|null $sleep Waits that many seconds.
     */
    public function __construct(
        private readonly wpdb $wpdb,
        private readonly Closure $box,
        ?Closure $now = null,
        ?Closure $sleep = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    public static function forSite(): self
    {
        global $wpdb;

        return new self($wpdb, static fn (): SecretBox => SecretBox::fromWordPress());
    }

    public static function optionName(string $name): string
    {
        return self::OPTION_PREFIX . hash('sha256', $name);
    }

    public static function lockName(string $name): string
    {
        return self::LOCK_PREFIX . hash('sha256', $name);
    }

    /**
     * The credential's token state, read past the object cache; null when there is none or it can't be opened.
     *
     * @return array<string, mixed>|null
     * @throws CredentialError CREDENTIALS_UNAVAILABLE without a usable key.
     */
    public function read(string $name): ?array
    {
        $sealed = $this->rawOption(self::optionName($name));
        if (null === $sealed) {
            return null;
        }
        $json = $this->box()->open($sealed);
        $state = null === $json ? null : json_decode($json, true);
        if (! is_array($state) || ! is_string($state['accessToken'] ?? null) || '' === $state['accessToken']) {
            return null;
        }

        return $state;
    }

    /**
     * Writes the credential's tokens (null deletes them) while its identity is still `$expectedIdentity`. The caller
     * holds the credential's lock.
     *
     * @param  array<string, mixed>|null $tokens
     * @return string 'written', or 'identity-changed' when the credential was edited or deleted (nothing written).
     * @throws ProviderError CONNECT_FAILED past `$deadline`.
     */
    public function write(string $name, ?array $tokens, string $expectedIdentity, float $deadline): string
    {
        $option = self::optionName($name);
        $sealed = null === $tokens ? null : $this->box()->seal((string) wp_json_encode($tokens));
        for (;;) {
            if ($this->identity($name) !== $expectedIdentity) {
                return 'identity-changed';
            }
            $landed = null === $sealed ? $this->deleteRow($option) : $this->upsert($option, $sealed);
            wp_cache_delete($option, 'options');
            if ($landed) {
                return 'written';
            }
            if ($this->clock() + self::POLL_SECONDS >= $deadline) {
                throw new ProviderError(
                    'CONNECT_FAILED',
                    'Couldn\'t save the new sign-in; reconnect if the next run fails',
                );
            }
            ($this->sleep)(self::POLL_SECONDS);
        }
    }

    /**
     * Deletes the credential's tokens, whatever its identity (an edit or a delete of the credential). The caller
     * holds the credential's lock.
     */
    /**
     * Whether tokens are stored for the credential, without opening them (so without the site's key).
     */
    public function has(string $name): bool
    {
        return null !== $this->rawOption(self::optionName($name));
    }

    public function delete(string $name): void
    {
        $option = self::optionName($name);
        $this->deleteRow($option);
        wp_cache_delete($option, 'options');
    }

    /**
     * The credential's identity as stored now, read past the object cache (`CredentialStore::identity()`); null when
     * it is gone or isn't an OAuth credential.
     */
    public function identity(string $name): ?string
    {
        $raw = $this->rawOption(CredentialStore::OPTION);
        $entries = CredentialStore::entries(null === $raw ? [] : maybe_unserialize($raw));

        return CredentialStore::entryIdentity($entries[$name] ?? null);
    }

    /**
     * Takes the credential's lock without waiting: `{token, deadline}`, the deadline being when a token write must
     * give up (10 s before the lock expires); null when another request holds it.
     *
     * @return array{token: string, deadline: float}|null
     */
    public function tryLock(string $name): ?array
    {
        $taken = $this->clock();
        $token = $this->lock()->acquire(self::lockName($name));

        return null === $token
            ? null
            : ['token' => $token, 'deadline' => $taken + self::LOCK_SECONDS - self::WRITE_MARGIN_SECONDS];
    }

    public function release(string $name, string $token): void
    {
        $this->lock()->release(self::lockName($name), $token);
    }

    /**
     * Runs `$run($deadline)` holding the credential's lock, waiting for it up to `$wait` seconds (trying every
     * 500 ms). The lock has no renewal: `$deadline` is when a token write must give up.
     *
     * @template T
     * @param  Closure(float): T $run
     * @return T
     * @throws CredentialError OAUTH_BUSY when the lock doesn't come free.
     */
    public function withLock(string $name, Closure $run, float $wait = self::WAIT_SECONDS): mixed
    {
        $until = $this->clock() + $wait;
        for (;;) {
            $held = $this->tryLock($name);
            if (null !== $held) {
                break;
            }
            if ($this->clock() >= $until) {
                throw new CredentialError('OAUTH_BUSY', self::BUSY_MESSAGE, 409);
            }
            ($this->sleep)(self::POLL_SECONDS);
        }
        try {
            return $run($held['deadline']);
        } finally {
            $this->release($name, $held['token']);
        }
    }

    private function lock(): OptionLock
    {
        return new OptionLock($this->wpdb, $this->now, self::LOCK_SECONDS);
    }

    private function rawOption(string $option): ?string
    {
        $t = $this->wpdb->options;
        $query = "SELECT option_value FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $option); // @phpstan-ignore argument.type
        $value = $this->wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_string($value) ? $value : null;
    }

    private function upsert(string $option, string $value): bool
    {
        $t = $this->wpdb->options;
        $query = "INSERT INTO {$t} (option_name, option_value, autoload) VALUES (%s, %s, 'off') "
            . 'ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $option, $value); // @phpstan-ignore argument.type

        // 1 inserted, 2 updated, 0 already held this value: each means it is stored. False is a failed write.
        return false !== $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function deleteRow(string $option): bool
    {
        $t = $this->wpdb->options;
        $query = "DELETE FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $option); // @phpstan-ignore argument.type

        return false !== $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function box(): SecretBox
    {
        return $this->opened ??= ($this->box)();
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }
}
