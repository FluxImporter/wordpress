<?php

declare(strict_types=1);

// A state record is single-use: each step reads and changes its row with its own statement, and only the request
// whose statement affects the row goes on. The options API would cache it and can't say whether a write won.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

namespace FluxImporter\Security;

use Closure;
use wpdb;

/**
 * The OAuth state records of the sign-in flow (connectors.md §10.3): one option per record,
 * `flux_importer_oauth_state_<sha256(state)>`, holding the record as JSON. It holds the PKCE verifier and, for at most
 * 120 s, the code, never a token; records may be stored plain (Wave 5 controller ruling), and live 600 s at most.
 *
 * - The callback stores the code with an `UPDATE … WHERE` the stored value is still the one it read, which held no
 *   code (`storeCode()`): of two callbacks only one stores it.
 * - Completion claims the record with a `DELETE` (`claim()`): only the request whose `DELETE` affects one row goes on,
 *   as `OptionLock` does.
 * - A site holds at most 20 open records: a new one drops the oldest past that, and expired ones are swept then.
 *
 * The record: `{credential, identity, verifier, tabSecretHash, redirectUri, userId, createdAt, profile, shop?,
 * code?, codeAt?}`, its times Unix epoch seconds.
 */
final class OAuthStates
{
    public const PREFIX = 'flux_importer_oauth_state_';

    /** How long a record lives (`OAUTH_STATE_TTL_MS`). */
    public const TTL_SECONDS = 600;

    /** How long a stored code waits for completion (`OAUTH_CODE_TTL_MS`). */
    public const CODE_TTL_SECONDS = 120;

    /** The most open records a site holds (`OAUTH_MAX_STATES`). */
    public const MAX = 20;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(): float|null $now The clock, in seconds.
     */
    public function __construct(private readonly wpdb $wpdb, ?Closure $now = null)
    {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public static function optionName(string $state): string
    {
        return self::PREFIX . hash('sha256', $state);
    }

    /**
     * Stores a new record under `$state`, after sweeping expired records and dropping the oldest past 19.
     *
     * @param array<string, mixed> $record
     */
    public function create(string $state, array $record): void
    {
        $now = $this->clock();
        $open = [];
        foreach ($this->all() as $name => $stored) {
            if ((int) ($stored['createdAt'] ?? 0) + self::TTL_SECONDS < $now) {
                $this->deleteRow($name);
                continue;
            }
            $open[$name] = (int) ($stored['createdAt'] ?? 0);
        }
        asort($open, SORT_NUMERIC);
        foreach (array_slice(array_keys($open), 0, max(0, count($open) - (self::MAX - 1))) as $name) {
            $this->deleteRow((string) $name);
        }
        $t = $this->wpdb->options;
        $query = "INSERT INTO {$t} (option_name, option_value, autoload) VALUES (%s, %s, 'off') "
            . 'ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)';
        $option = self::optionName($state);
        $value = self::encode($record);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $option, $value); // @phpstan-ignore argument.type
        $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * The record stored under `$state`, read past the object cache, with the raw value `storeCode()` compares;
     * null when there is none.
     *
     * @return array{record: array<string, mixed>, raw: string}|null
     */
    public function read(string $state): ?array
    {
        if ('' === $state) {
            return null;
        }
        $t = $this->wpdb->options;
        $query = "SELECT option_value FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, self::optionName($state)); // @phpstan-ignore argument.type
        $raw = $this->wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if (! is_string($raw)) {
            return null;
        }
        $record = json_decode($raw, true);

        return is_array($record) ? ['record' => $record, 'raw' => $raw] : ['record' => [], 'raw' => $raw];
    }

    /**
     * Whether a record has run out: 600 s from its start, or 120 s from its code.
     *
     * @param array<string, mixed> $record
     */
    public function expired(array $record): bool
    {
        $now = $this->clock();
        if (! is_int($record['createdAt'] ?? null) || $record['createdAt'] + self::TTL_SECONDS < $now) {
            return true;
        }

        return is_int($record['codeAt'] ?? null) && $record['codeAt'] + self::CODE_TTL_SECONDS < $now;
    }

    /**
     * Adds `code` and `codeAt` to the record while it still holds the value read (which had no code). False when
     * another request changed or deleted it first.
     */
    public function storeCode(string $state, string $raw, string $code): bool
    {
        $record = json_decode($raw, true);
        if (! is_array($record) || isset($record['code'])) {
            return false;
        }
        $record['code'] = $code;
        $record['codeAt'] = (int) $this->clock();
        $t = $this->wpdb->options;
        $query = "UPDATE {$t} SET option_value = %s WHERE option_name = %s AND option_value = %s";
        $option = self::optionName($state);
        $value = self::encode($record);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $value, $option, $raw); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Deletes the record and says whether this request deleted it: of two that claim one record, one gets true.
     */
    public function claim(string $state): bool
    {
        return 1 === $this->deleteRow(self::optionName($state));
    }

    public function delete(string $state): void
    {
        $this->deleteRow(self::optionName($state));
    }

    /**
     * Every record by option name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function all(): array
    {
        $t = $this->wpdb->options;
        $query = "SELECT option_name, option_value FROM {$t} WHERE option_name LIKE %s";
        $like = $this->wpdb->esc_like(self::PREFIX) . '%';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $like); // @phpstan-ignore argument.type
        $rows = $this->wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $record = json_decode((string) ($row['option_value'] ?? ''), true);
            $out[(string) ($row['option_name'] ?? '')] = is_array($record) ? $record : [];
        }

        return $out;
    }

    private function deleteRow(string $name): int
    {
        $t = $this->wpdb->options;
        $query = "DELETE FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $name); // @phpstan-ignore argument.type

        return (int) $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function encode(array $record): string
    {
        return (string) wp_json_encode($record, JSON_UNESCAPED_SLASHES);
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }
}
