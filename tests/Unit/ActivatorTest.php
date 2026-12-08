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

        Activator::activate(new Migrator(currentVersion: 3), false);

        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls']);
        self::assertCount(1, $GLOBALS['wp_test_calls']['dbDelta']);
    }

    public function test_network_deactivation_unschedules_each_sites_tick(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];
        $GLOBALS['wp_test_cron'] = [['timestamp' => 1, 'hook' => 'flux_importer_tick', 'args' => []]];

        Deactivator::deactivate(true);

        self::assertSame([1, 2], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame([], $GLOBALS['wp_test_cron']);
    }
}
