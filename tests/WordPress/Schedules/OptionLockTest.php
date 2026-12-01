<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Schedules;

use FluxImporter\Schedules\OptionLock;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The per-schedule lock (spec C7): one options row, inserted by one request only, with a 10-minute expiry.
 */
final class OptionLockTest extends TestCase
{
    public function test_one_holder_until_release_or_expiry(): void
    {
        global $wpdb;
        $now = 1_800_000_000.0;
        $lock = new OptionLock($wpdb, static function () use (&$now): float {
            return $now;
        });
        $name = 'flux_importer_schedule_lock_test';

        $first = $lock->acquire($name);
        self::assertIsString($first);
        self::assertNull($lock->acquire($name), 'held');
        self::assertSame(OptionLock::TTL_SECONDS, 600);
        $stored = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $name,
        ));
        self::assertSame((int) $now + 600 . ':' . $first, $stored);
        self::assertSame('off', (string) $wpdb->get_var($wpdb->prepare(
            "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
            $name,
        )), 'never autoloaded');

        $lock->release($name, 'not mine');
        self::assertNull($lock->acquire($name), 'only the holder releases it');
        $lock->release($name, $first);
        $second = $lock->acquire($name);
        self::assertIsString($second);

        // A holder that died leaves it to run out.
        $now += 601;
        $third = $lock->acquire($name);
        self::assertIsString($third);
        self::assertNotSame($second, $third);
        $lock->release($name, $second);
        self::assertNull($lock->acquire($name), 'the old holder\'s release leaves the new lock alone');
        $lock->release($name, $third);
    }

    public function test_add_option_would_let_two_racers_in(): void
    {
        global $wpdb;
        $name = 'flux_importer_lock_race_probe';
        // add_option() writes with ON DUPLICATE KEY UPDATE: the second racer, past its cache check, still "wins".
        self::assertTrue(add_option($name, 'a', '', false));
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($name, 'options');
        $second = $wpdb->query($wpdb->prepare(
            "INSERT INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s) "
            . 'ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), '
            . '`autoload` = VALUES(`autoload`)',
            $name,
            'b',
            'off',
        ));
        self::assertSame(2, $second, 'what add_option() sends reports a row written for the second racer too');
        $ignored = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s)",
            $name,
            'c',
            'off',
        ));
        self::assertSame(0, $ignored, 'INSERT IGNORE does not');
    }
}
