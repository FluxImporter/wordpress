<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use FluxImporter\Multisite\SiteLifecycle;
use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_calls'] = [];

        global $wpdb;
        $wpdb = new \wpdb();

        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'flux-importer/fluximporter.php');
        }
    }

    public function test_it_drops_the_tables_and_removes_only_what_this_plugin_declares(): void
    {
        // The option name is shared with the predecessor plugin, which keeps its API key
        // there; uninstalling this plugin must not take it. The ai section, however, is
        // declared by this plugin now, so it is removed by design.
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'legacy'  => ['flag' => 1],
            'ai'      => ['provider' => 'openai', 'api_key' => 'sk-x'],
        ];
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;
        $GLOBALS['wp_test_options']['flux_importer_credentials'] = ['token' => ['kind' => 'secret', 'value' => 'fx1:x']];
        $GLOBALS['wp_test_options']['flux_importer_cron_token'] = str_repeat('a', 64);
        $GLOBALS['wp_test_options']['flux_importer_migration_failure'] = ['message' => 'x', 'at' => '2026-12-08T00:00:00Z'];
        $GLOBALS['wp_test_cron'] = [
            ['timestamp' => 1, 'hook' => 'flux_importer_tick', 'args' => []],
            ['timestamp' => 2, 'hook' => 'flux_importer_tick', 'args' => ['continue']],
            ['timestamp' => 3, 'hook' => 'someone_else', 'args' => []],
        ];
        $uploads = sys_get_temp_dir() . '/flux-uninstall-' . bin2hex(random_bytes(4));
        $GLOBALS['wp_test_uploads_base'] = $uploads;
        $files = ['staged/0123456789abcdef0123456789abcdef', 'staged/.htaccess', 'parts/index.php', 'uploads/web.config'];
        $files[] = 'uploads/0123456789abcdef0123456789abcdef.csv';
        foreach ($files as $file) {
            @mkdir(dirname($uploads . '/flux-importer/' . $file), 0700, true);
            file_put_contents($uploads . '/flux-importer/' . $file, 'x');
        }

        require dirname(__DIR__, 2) . '/uninstall.php';

        self::assertSame(
            ['legacy' => ['flag' => 1]],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
        self::assertArrayNotHasKey('flux_importer_db_version', $GLOBALS['wp_test_options']);
        self::assertArrayNotHasKey('flux_importer_credentials', $GLOBALS['wp_test_options']);
        self::assertArrayNotHasKey('flux_importer_cron_token', $GLOBALS['wp_test_options']);
        self::assertArrayNotHasKey('flux_importer_migration_failure', $GLOBALS['wp_test_options']);
        self::assertSame(['someone_else'], array_column($GLOBALS['wp_test_cron'], 'hook'), 'every tick goes');
        self::assertDirectoryDoesNotExist($uploads . '/flux-importer');
        // GLOB_BRACE is undefined on musl and Solaris builds, where using it is a fatal error.
        self::assertStringNotContainsString('GLOB_BRACE', (string) file_get_contents(dirname(__DIR__, 2) . '/uninstall.php'));
        @rmdir($uploads);
        // The importers table is dropped too, for a site uninstalled before the v6 migration ran.
        self::assertSame([
            'DROP TABLE IF EXISTS `wp_fluximporter_templates`',
            'DROP TABLE IF EXISTS `wp_fluximporter_files`',
            'DROP TABLE IF EXISTS `wp_fluximporter_sources`',
            'DROP TABLE IF EXISTS `wp_fluximporter_schedules`',
            'DROP TABLE IF EXISTS `wp_fluximporter_jobs`',
            'DROP TABLE IF EXISTS `wp_fluximporter_records`',
            'DROP TABLE IF EXISTS `wp_fluximporter_journal`',
            'DROP TABLE IF EXISTS `wp_fluximporter_notifications`',
            'DROP TABLE IF EXISTS `wp_fluximporter_importers`',
            'DROP TABLE IF EXISTS `wp_fluximporter_logs`',
            "DELETE FROM wp_options WHERE option_name LIKE 'flux\\\\_importer\\\\_schedule\\\\_lock\\\\_%'",
            "DELETE FROM wp_options WHERE option_name LIKE 'flux\\\\_importer\\\\_job\\\\_lock\\\\_%'",
            // OAuth tokens, their locks and the sign-in state records.
            "DELETE FROM wp_options WHERE option_name LIKE 'flux\\\\_importer\\\\_oauth\\\\_%'",
            "DELETE FROM wp_options WHERE option_name LIKE 'flux\\\\_importer\\\\_publish\\\\_warning\\\\_%'",
            // Its own transients only: the re-import failures, one per user, by their prefix.
            "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_flux\\\\_importer\\\\_reimport\\\\_%'",
            "DELETE FROM wp_options WHERE option_name LIKE '\\\\_transient\\\\_timeout\\\\_flux\\\\_importer\\\\_reimport\\\\_%'",
        ], $GLOBALS['wp_test_calls']['wpdb_query']);
        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls'], 'a single site switches nowhere');
        // Users are shared by a network's sites: the rollback's sign-in mark goes once, for every user.
        self::assertSame(
            [['type' => 'user', 'objectId' => 0, 'key' => '_flux_importer_signed_in', 'value' => '', 'all' => true]],
            $GLOBALS['wp_test_calls']['delete_metadata'],
        );
    }

    public function test_on_a_network_it_visits_every_site_of_every_network(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [
            ['id' => 1, 'network_id' => 1],
            ['id' => 2, 'network_id' => 1],
            ['id' => 7, 'network_id' => 2],
        ];
        self::everySiteHasTables();

        require dirname(__DIR__, 2) . '/uninstall.php';

        self::assertSame([1, 2, 7], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertCount(3, $GLOBALS['wp_test_calls']['restore_current_blog']);
        self::assertSame(1, get_current_blog_id(), 'back on the site it started on');
        self::assertSame('wp_', $GLOBALS['wpdb']->prefix);
        self::assertSame([
            'DROP TABLE IF EXISTS `wp_fluximporter_templates`',
            'DROP TABLE IF EXISTS `wp_2_fluximporter_templates`',
            'DROP TABLE IF EXISTS `wp_7_fluximporter_templates`',
        ], self::drops('fluximporter_templates`'));
        self::assertSame(['admin'], $GLOBALS['wp_test_calls']['wp_raise_memory_limit']);
        self::assertSame(['flux_importer_uninstall_cursor'], $GLOBALS['wp_test_calls']['delete_site_option']);
        self::assertArrayNotHasKey('wp_die', $GLOBALS['wp_test_calls']);
        self::assertCount(1, $GLOBALS['wp_test_calls']['delete_metadata'], 'the users\' sign-in mark goes once');
    }

    public function test_on_a_network_it_skips_the_sites_the_plugin_never_ran_on(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];

        require dirname(__DIR__, 2) . '/uninstall.php';

        self::assertArrayNotHasKey('switch_to_blog', $GLOBALS['wp_test_calls'], 'read without switching to them');
        self::assertArrayNotHasKey('wpdb_query', $GLOBALS['wp_test_calls'], 'no version, no failure, no table');
    }

    public function test_a_network_pass_out_of_time_goes_on_where_it_stopped(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [
            ['id' => 1, 'network_id' => 1],
            ['id' => 2, 'network_id' => 1],
            ['id' => 7, 'network_id' => 2],
        ];
        self::everySiteHasTables();

        // No time left: one site a pass, and the cursor says where the next goes on.
        self::assertFalse(SiteLifecycle::uninstallNetwork(0.0));
        self::assertSame([1], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(1, get_site_option(SiteLifecycle::UNINSTALL_CURSOR));
        self::assertFalse(SiteLifecycle::uninstallNetwork(0.0));
        self::assertSame([1, 2], $GLOBALS['wp_test_calls']['switch_to_blog']);
        self::assertSame(2, get_site_option(SiteLifecycle::UNINSTALL_CURSOR));

        self::assertTrue(SiteLifecycle::uninstallNetwork(null));
        self::assertSame([1, 2, 7], $GLOBALS['wp_test_calls']['switch_to_blog'], 'each site once');
        self::assertFalse(get_site_option(SiteLifecycle::UNINSTALL_CURSOR));
    }

    public function test_a_network_uninstall_drops_the_tables_of_sites_that_no_longer_exist(): void
    {
        $GLOBALS['wp_test_multisite'] = true;
        $GLOBALS['wp_test_sites'] = [['id' => 1, 'network_id' => 1], ['id' => 2, 'network_id' => 1]];
        $GLOBALS['wpdb'] = new class () extends \wpdb {
            /** @return list<string> */
            public function get_col(string $query): array
            {
                if (! str_starts_with($query, 'SHOW TABLES')) {
                    return parent::get_col($query);
                }
                return [
                    'wp_fluximporter_templates',
                    'wp_2_fluximporter_records',
                    'wp_8_fluximporter_jobs',
                    'wp_9_fluximporter_jobs',
                    'wp_9_fluximporter_journal',
                    'wp_9_fluximporter_someone_elses',
                    'wp_9x_fluximporter_jobs',
                ];
            }

            public function get_var(string $query): mixed
            {
                // `wp_8_` is another WordPress install in the same database: it has its own options table.
                return 1 === preg_match('/SHOW TABLES .*8.{1,4}options/', $query) ? 'wp_8_options' : null;
            }
        };

        self::assertTrue(SiteLifecycle::uninstallNetwork(null));

        self::assertSame([
            'DROP TABLE IF EXISTS `wp_9_fluximporter_jobs`',
            'DROP TABLE IF EXISTS `wp_9_fluximporter_journal`',
        ], $GLOBALS['wp_test_calls']['wpdb_query']);
    }

    /**
     * Every site has the plugin's tables. (The stub's options are shared by its sites, so they can't say it.)
     */
    private static function everySiteHasTables(): void
    {
        $GLOBALS['wpdb'] = new class () extends \wpdb {
            public function get_var(string $query): mixed
            {
                return str_starts_with($query, 'SHOW TABLES') ? 'a_table' : null;
            }
        };
    }

    /**
     * The `DROP TABLE` queries of the table `$suffix` ends.
     *
     * @return list<string>
     */
    private static function drops(string $suffix): array
    {
        return array_values(array_filter(
            $GLOBALS['wp_test_calls']['wpdb_query'],
            static fn (string $q): bool => str_contains($q, $suffix),
        ));
    }
}
