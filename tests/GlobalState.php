<?php

declare(strict_types=1);

namespace FluxImporter\Tests;

/**
 * Snapshot and restore of the WordPress stub globals shared by the whole suite.
 *
 * The stubs in tests/wp-functions.php keep their state in $GLOBALS, so whatever a test
 * registers there — a filter callback, a wp_insert_* override, a fake post — outlives that
 * test unless it happens to clean up after itself. Several classes only reset the globals
 * they care about in setUp(), which protects their own siblings but leaves the last test in
 * the class free to strand state for whichever class PHPUnit runs next. Restoring the
 * pristine snapshot before every test makes the suite order-independent no matter what an
 * individual test leaves behind.
 */
final class GlobalState
{
    private const PREFIX = 'wp_test_';

    /** @var array<string, mixed> */
    private static array $pristine = [];

    /**
     * Records the stub globals as they stand once the bootstrap has run and before any
     * test has had a chance to touch them.
     */
    public static function capture(): void
    {
        self::$pristine = [];
        foreach ($GLOBALS as $key => $value) {
            if (str_starts_with((string) $key, self::PREFIX)) {
                self::$pristine[$key] = $value;
            }
        }
    }

    /**
     * Returns the stub globals to their captured values, dropping any key a test added.
     */
    public static function restore(): void
    {
        foreach (array_keys($GLOBALS) as $key) {
            $name = (string) $key;
            if (str_starts_with($name, self::PREFIX) && ! array_key_exists($name, self::$pristine)) {
                unset($GLOBALS[$name]);
            }
        }

        foreach (self::$pristine as $key => $value) {
            $GLOBALS[$key] = $value;
        }
    }
}
