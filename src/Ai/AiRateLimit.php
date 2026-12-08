<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use Closure;
use wpdb;

// The count is one options row read and written by its own atomic statements: the options API would cache it.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * At most 30 AI mapping suggestions per site per UTC hour (EmDash `rate-limit.ts`), counted before the call in the
 * options row `flux_importer_ai_usage` as `<YYYY-MM-DDTHH>:<count>`. Each write applies only while the row still
 * holds the value read (`INSERT IGNORE`, or `UPDATE … WHERE option_value = <read>`), so two requests can't both take
 * the last call; a request that loses five races is refused: the limit fails closed.
 */
final class AiRateLimit implements CallLimitInterface
{
    public const OPTION = 'flux_importer_ai_usage';
    public const CALLS_PER_HOUR = 30;
    public const ATTEMPTS = 5;

    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * @param wpdb                $wpdb The database.
     * @param Closure(): int|null $now  The clock, in seconds.
     */
    public function __construct(private readonly wpdb $wpdb, ?Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => time();
    }

    /** The UTC hour of a time, as `YYYY-MM-DDTHH`. */
    public static function utcHour(int $seconds): string
    {
        return gmdate('Y-m-d\TH', $seconds);
    }

    public function take(): bool
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; ++$attempt) {
            $read = $this->read();
            // The hour is read in each attempt, so a rollover between attempts counts afresh; a stored hour later
            // than now also reads as fresh, so a clock that steps back never wedges the limit.
            $hour = self::utcHour(($this->now)());
            $used = 0;
            $stored = null === $read ? 0 : preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}):(\d+)$/D', $read, $m);
            if (1 === $stored && $m[1] === $hour) {
                $used = (int) $m[2];
            }
            if ($used >= self::CALLS_PER_HOUR) {
                return false;
            }
            $next = $hour . ':' . ($used + 1);
            if (null === $read ? $this->insert($next) : $this->replace($read, $next)) {
                return true;
            }
        }

        return false;
    }

    private function read(): ?string
    {
        $t = $this->wpdb->options;
        $query = "SELECT option_value FROM {$t} WHERE option_name = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, self::OPTION); // @phpstan-ignore argument.type
        $value = $this->wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return is_string($value) ? $value : null;
    }

    private function insert(string $value): bool
    {
        $t = $this->wpdb->options;
        $query = "INSERT IGNORE INTO {$t} (option_name, option_value, autoload) VALUES (%s, %s, 'off')";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, self::OPTION, $value); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    private function replace(string $read, string $value): bool
    {
        $t = $this->wpdb->options;
        $query = "UPDATE {$t} SET option_value = %s WHERE option_name = %s AND option_value = %s";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the core options table
        $sql = (string) $this->wpdb->prepare($query, $value, self::OPTION, $read); // @phpstan-ignore argument.type

        return 1 === $this->wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }
}
