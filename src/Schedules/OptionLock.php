<?php

declare(strict_types=1);

namespace FluxImporter\Schedules;

use Closure;
use wpdb;

// The lock is one options row written and read by its own atomic statements: the options API would cache it.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * A lock in the options table (spec C7): the row `$name` holds `<expiry>:<token>`. `INSERT IGNORE` adds it for one
 * request only; `add_option()` can't, as it writes with `ON DUPLICATE KEY UPDATE`, which reports success to a second
 * racer whose value differs. A holder that dies leaves the row to run out after `TTL_SECONDS`, or the shorter time a
 * lock is made with.
 */
final class OptionLock implements LockInterface
{
    public const TTL_SECONDS = 600;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param wpdb                  $wpdb The database.
     * @param Closure(): float|null $now  The clock, in seconds.
     * @param int                   $ttl  How long a holder that dies keeps the lock, in seconds.
     */
    public function __construct(
        private readonly wpdb $wpdb,
        ?Closure $now = null,
        private readonly int $ttl = self::TTL_SECONDS
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function acquire(string $name): ?string
    {
        $now = (int) ($this->now)();
        $token = bin2hex(random_bytes(16));
        if ($this->insert($name, ($now + $this->ttl) . ':' . $token)) {
            return $token;
        }
        $held = $this->held($name);
        if (null === $held || (int) strtok($held, ':') > $now) {
            return null;
        }
        // Expired: removed only while it still holds the value read, so of two requests one takes it.
        $this->deleteValue($name, $held);

        return $this->insert($name, ($now + $this->ttl) . ':' . $token) ? $token : null;
    }

    public function release(string $name, string $token): void
    {
        $held = $this->held($name);
        if (null !== $held && str_ends_with($held, ':' . $token)) {
            $this->deleteValue($name, $held);
        }
    }

    private function held(string $name): ?string
    {
        $t = $this->wpdb->options;
        $query = "SELECT option_value FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $name); // @phpstan-ignore argument.type
        $held = $this->wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_string($held) ? $held : null;
    }

    private function insert(string $name, string $value): bool
    {
        $t = $this->wpdb->options;
        $query = "INSERT IGNORE INTO {$t} (option_name, option_value, autoload) VALUES (%s, %s, 'off')";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $name, $value); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function deleteValue(string $name, string $value): void
    {
        $t = $this->wpdb->options;
        $query = "DELETE FROM {$t} WHERE option_name = %s AND option_value = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $name, $value); // @phpstan-ignore argument.type
        $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }
}
