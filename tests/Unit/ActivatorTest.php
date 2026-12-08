<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use FluxImporter\Activator;
use FluxImporter\Deactivator;
use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class ActivatorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wpdb'] = new \wpdb();
    }

    public function test_activate_runs_migrator(): void
    {
        Activator::activate(new Migrator(currentVersion: 3));

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(3, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_deactivate_flushes_rewrite_rules(): void
    {
        Deactivator::deactivate();

        self::assertArrayHasKey('flush_rewrite_rules', $GLOBALS['wp_test_calls']);
    }

    public function test_network_activation_installs_each_site_of_the_network(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];

        Activator::activate(new Migrator(currentVersion: 3), true);

        self::assertSame([1, 2], $GLOBALS['wp_test_calls']['switch_to_blog']);
        // The stub's options are shared by its sites, so only the first runs the migration here; the real-WordPress
        // suite checks every site's tables (Multisite\SiteLifecycleTest).
        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(1, get_current_blog_id());
    }

    public function test_activation_on_one_site_of_a_network_touches_that_site_only(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];
        // An uninstall that stopped part way left its cursor: the next one walks every site again.
        $GLOBALS['wp_test_network_options'][1]['flux_importer_uninstall_cursor'] = 2;

        Activator::activate(new Migrator(currentVersion: 3), false);

        self::assertFalse(get_site_option('flux_importer_uninstall_cursor'));

        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls']);
        self::assertCount(1, $GLOBALS['wp_test_calls']['dbDelta']);
    }

    public function test_network_deactivation_unschedules_each_sites_tick(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [
            ['id' => 1, 'network_id' => 1],
            ['id' => 2, 'network_id' => 1],
            ['id' => 3, 'network_id' => 1],
            ['id' => 4, 'network_id' => 2],
        ];
        $GLOBALS['wp_test_cron'] = [['timestamp' => 1, 'hook' => 'flux_importer_tick', 'args' => []]];
        // Site 2's `cron` option has no tick. (The stub's cron is shared by its sites, so it can't say it.)
        $GLOBALS['wpdb'] = new class () extends \wpdb {
            public function get_var(string $query): mixed
            {
                $GLOBALS['wp_test_calls']['cron_checks'][] = $query;
                return str_contains($query, 'FROM wp_2_options') ? null : '1';
            }
        };

        Deactivator::deactivate(true);

        self::assertSame([1, 3], $GLOBALS['wp_test_calls']['switch_to_blog'], 'with no time limit; site 2 is skipped');
        self::assertCount(3, $GLOBALS['wp_test_calls']['cron_checks'], 'the network\'s sites only');
        self::assertStringContainsString("option_name = 'cron'", $GLOBALS['wp_test_calls']['cron_checks'][0]);
        self::assertSame([], $GLOBALS['wp_test_cron']);
    }
}
