<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Closure;
use wpdb;

/**
 * The stub `wpdb` with an options table that runs the statements `OptionLock`, `OAuthTokenStore` and `OAuthStates`
 * send, over the same `wp_test_options` that `get_option()` and `update_option()` read and write. An array stored
 * through the options API reads back serialised, as it does from MySQL.
 *
 * - `$failUpserts`: that many `INSERT … ON DUPLICATE KEY UPDATE` statements fail (a lost write) before one lands.
 * - `$before`: runs before each options statement, with the SQL, so a test can act as a concurrent request.
 */
final class OptionsDb extends wpdb
{
    public int $failUpserts = 0;

    /** @var (Closure(string): void)|null */
    public ?Closure $before = null;

    /** @var list<string> Every options statement, in order. */
    public array $statements = [];

    private const LITERAL = "'((?:[^'\\\\]|\\\\.)*)'";

    public function query(string $query): bool|int
    {
        if (! str_contains($query, $this->options)) {
            return parent::query($query);
        }
        $this->statements[] = $query;
        if (null !== $this->before) {
            ($this->before)($query);
        }
        $l = self::LITERAL;
        $t = preg_quote($this->options, '/');
        if (1 === preg_match("/^INSERT IGNORE INTO {$t} \\(option_name, option_value, autoload\\) VALUES \\({$l}, {$l}, 'off'\\)$/s", $query, $m)) {
            $name = stripslashes($m[1]);
            if (array_key_exists($name, $this->table())) {
                return 0;
            }
            $GLOBALS['wp_test_options'][$name] = stripslashes($m[2]);
            return 1;
        }
        if (1 === preg_match("/^INSERT INTO {$t} \\(option_name, option_value, autoload\\) VALUES \\({$l}, {$l}, 'off'\\) ON DUPLICATE KEY UPDATE/s", $query, $m)) {
            if ($this->failUpserts > 0) {
                $this->failUpserts--;
                return false;
            }
            $name = stripslashes($m[1]);
            $value = stripslashes($m[2]);
            $had = $this->table()[$name] ?? null;
            $GLOBALS['wp_test_options'][$name] = $value;
            if (null === $had) {
                return 1;
            }
            return $had === $value ? 0 : 2;
        }
        if (1 === preg_match("/^UPDATE {$t} SET option_value = {$l} WHERE option_name = {$l} AND option_value = {$l}$/s", $query, $m)) {
            $name = stripslashes($m[2]);
            if (($this->raw($name)) !== stripslashes($m[3])) {
                return 0;
            }
            $GLOBALS['wp_test_options'][$name] = stripslashes($m[1]);
            return 1;
        }
        if (1 === preg_match("/^DELETE FROM {$t} WHERE option_name = {$l}(?: AND option_value = {$l})?$/s", $query, $m)) {
            $name = stripslashes($m[1]);
            if (! array_key_exists($name, $this->table())) {
                return 0;
            }
            if (isset($m[2]) && $this->raw($name) !== stripslashes($m[2])) {
                return 0;
            }
            unset($GLOBALS['wp_test_options'][$name]);
            return 1;
        }

        return parent::query($query);
    }

    public function get_var(string $query): mixed
    {
        $l = self::LITERAL;
        $t = preg_quote($this->options, '/');
        if (1 === preg_match("/^SELECT option_value FROM {$t} WHERE option_name = {$l}$/s", $query, $m)) {
            $this->statements[] = $query;
            if (null !== $this->before) {
                ($this->before)($query);
            }
            return $this->raw(stripslashes($m[1]));
        }

        return parent::get_var($query);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, string $output = ARRAY_A): array
    {
        $l = self::LITERAL;
        $t = preg_quote($this->options, '/');
        if (1 === preg_match("/^SELECT option_name, option_value FROM {$t} WHERE option_name LIKE {$l}$/s", $query, $m)) {
            $this->statements[] = $query;
            $prefix = stripcslashes(rtrim(stripslashes($m[1]), '%'));
            $rows = [];
            foreach (array_keys($this->table()) as $name) {
                if (str_starts_with((string) $name, $prefix)) {
                    $rows[] = ['option_name' => (string) $name, 'option_value' => $this->raw((string) $name)];
                }
            }
            return $rows;
        }

        return parent::get_results($query, $output);
    }

    /**
     * The option names that start with `$prefix`.
     *
     * @return list<string>
     */
    public function names(string $prefix): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($this->table())),
            static fn (string $name): bool => str_starts_with($name, $prefix),
        ));
    }

    /**
     * The stored value as MySQL would answer it.
     */
    public function raw(string $name): ?string
    {
        if (! array_key_exists($name, $this->table())) {
            return null;
        }
        $value = $this->table()[$name];

        return is_string($value) ? $value : serialize($value);
    }

    /**
     * @return array<string, mixed>
     */
    private function table(): array
    {
        $options = $GLOBALS['wp_test_options'] ?? [];

        return is_array($options) ? $options : [];
    }
}
