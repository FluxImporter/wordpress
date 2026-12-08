<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Multisite;

use FluxImporter\Multisite\SiteLifecycle;
use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Site;

final class SiteLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wpdb'] = new \wpdb();
        $GLOBALS['wp_test_multisite'] = true;
    }

    public function test_register_hooks_around_cores_own_site_setup_and_teardown(): void
    {
        $lifecycle = $this->lifecycle();
        $lifecycle->register();

        $hooks = array_map(
            static fn (array $c): array => [$c['hook'], $c['priority']],
            $GLOBALS['wp_test_calls']['add_action'],
        );
        self::assertSame([
            // After core's install (10), which makes the site's tables.
            ['wp_initialize_site', 20],
            // Before core's teardown (10), which drops the site's options table and uploads.
            ['wp_uninitialize_site', 5],
            ['wp_delete_site', 10],
        ], $hooks);
    }

    public function test_a_new_site_is_installed_only_while_network_active(): void
    {
        $lifecycle = $this->lifecycle();

        $lifecycle->initializeSite(new WP_Site(4));
        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls'], 'not network-active: nothing');
        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls']);

        // Active on another network only.
        $GLOBALS['wp_test_network_options'][2]['active_sitewide_plugins'] = ['flux-importer/fluximporter.php' => 1];
        $lifecycle->initializeSite(new WP_Site(4));
        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls']);

        $GLOBALS['wp_test_network_options'][1]['active_sitewide_plugins'] = ['flux-importer/fluximporter.php' => 1];
        $lifecycle->initializeSite(new WP_Site(4));
        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame([4], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(1, get_current_blog_id());
        self::assertSame(['flux_importer_tick'], array_column($GLOBALS['wp_test_cron'], 'hook'));
    }

    public function test_a_deleted_site_loses_its_tables_by_its_own_prefix(): void
    {
        $this->lifecycle()->deleteSite(new WP_Site(9));

        self::assertContains('DROP TABLE IF EXISTS `wp_9_fluximporter_jobs`', $GLOBALS['wp_test_calls']['wpdb_query']);
        self::assertContains('DROP TABLE IF EXISTS `wp_9_fluximporter_logs`', $GLOBALS['wp_test_calls']['wpdb_query']);
        self::assertCount(
            count(Migrator::TABLES) + count(Migrator::LEGACY_TABLES),
            $GLOBALS['wp_test_calls']['wpdb_query'],
        );
        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls']);
    }

    public function test_an_uninitialized_site_is_cleaned_inside_its_own_context(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 18;

        $this->lifecycle()->uninitializeSite(new WP_Site(5));

        $seen = $GLOBALS['wp_test_calls']['wpdb_query'];
        self::assertContains('DROP TABLE IF EXISTS `wp_5_fluximporter_templates`', $seen);
        self::assertContains(
            "DELETE FROM wp_5_options WHERE option_name LIKE 'flux\\\\_importer\\\\_schedule\\\\_lock\\\\_%'",
            $seen,
        );
        self::assertArrayNotHasKey('flux_importer_db_version', $GLOBALS['wp_test_options']);
        self::assertSame([5], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(1, get_current_blog_id());
    }

    public function test_an_uninitialized_site_without_the_plugins_data_is_left_alone(): void
    {
        $this->lifecycle()->uninitializeSite(new WP_Site(5));

        self::assertArrayNotHasKey('wpdb_query', $GLOBALS['wp_test_calls']);
        self::assertSame(1, get_current_blog_id());
    }

    public function test_each_site_reads_every_page_of_the_network(): void
    {
        $GLOBALS['wp_test_sites'] = array_map(
            static fn (int $id): array => ['id' => $id, 'network_id' => $id > 200 ? 2 : 1],
            range(1, 230),
        );
        $visited = [];

        $done = SiteLifecycle::eachSite(static function () use (&$visited): void {
            $visited[] = get_current_blog_id();
        }, 1, null);

        self::assertSame(200, $done);
        self::assertSame(range(1, 200), $visited);
        self::assertSame([0, 100, 200], array_column($GLOBALS['wp_test_calls']['get_sites'], 'offset'));
        self::assertSame(1, get_current_blog_id());
    }

    public function test_each_site_stops_at_its_budget_after_one_site(): void
    {
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];

        self::assertSame(1, SiteLifecycle::eachSite(static fn () => null, 1, 0.0));
        self::assertSame([1], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(2, SiteLifecycle::eachSite(static fn () => null, 1, 60.0));
    }

    public function test_network_activation_installs_the_current_network_only(): void
    {
        $GLOBALS['wp_test_sites'] = [
            ['id' => 1, 'network_id' => 1],
            ['id' => 2, 'network_id' => 1],
            ['id' => 3, 'network_id' => 2],
        ];

        self::assertSame(2, $this->lifecycle()->installNetwork(60.0));
        self::assertSame([1, 2], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(1, $GLOBALS['wp_test_calls']['get_sites'][0]['network_id']);
    }

    public function test_in_site_switches_back_when_the_work_throws(): void
    {
        try {
            SiteLifecycle::inSite(3, static function (): void {
                throw new RuntimeException('boom');
            });
            self::fail('The exception was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(1, get_current_blog_id());
        self::assertSame('wp_', $GLOBALS['wpdb']->prefix);
        self::assertSame([3], $GLOBALS['wp_test_calls']['restore_current_blog']);
    }

    public function test_budget_never_exceeds_network_budget(): void
    {
        self::assertLessThanOrEqual(SiteLifecycle::NETWORK_BUDGET_SECONDS, SiteLifecycle::budget());
        self::assertGreaterThan(0.0, SiteLifecycle::budget());
    }

    private function lifecycle(): SiteLifecycle
    {
        return new SiteLifecycle(new Migrator(currentVersion: 18), 'flux-importer/fluximporter.php');
    }
}
