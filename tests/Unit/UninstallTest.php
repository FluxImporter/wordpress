<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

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
        $GLOBALS['wp_test_cron'] = [
            ['timestamp' => 1, 'hook' => 'flux_importer_tick', 'args' => []],
            ['timestamp' => 2, 'hook' => 'flux_importer_tick', 'args' => ['continue']],
            ['timestamp' => 3, 'hook' => 'someone_else', 'args' => []],
        ];
        $uploads = sys_get_temp_dir() . '/flux-uninstall-' . bin2hex(random_bytes(4));
        $GLOBALS['wp_test_uploads_base'] = $uploads;
        foreach (['staged/0123456789abcdef0123456789abcdef', 'staged/.htaccess', 'parts/index.php'] as $file) {
            @mkdir(dirname($uploads . '/flux-importer/' . $file), 0700, true);
            file_put_contents($uploads . '/flux-importer/' . $file, 'x');
        }

        require_once dirname(__DIR__, 2) . '/uninstall.php';

        self::assertSame(
            ['legacy' => ['flag' => 1]],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
        self::assertArrayNotHasKey('flux_importer_db_version', $GLOBALS['wp_test_options']);
        self::assertArrayNotHasKey('flux_importer_credentials', $GLOBALS['wp_test_options']);
        self::assertArrayNotHasKey('flux_importer_cron_token', $GLOBALS['wp_test_options']);
        self::assertSame(['someone_else'], array_column($GLOBALS['wp_test_cron'], 'hook'), 'every tick goes');
        self::assertDirectoryDoesNotExist($uploads . '/flux-importer');
        // GLOB_BRACE is undefined on musl and Solaris builds, where using it is a fatal error.
        self::assertStringNotContainsString('GLOB_BRACE', (string) file_get_contents(dirname(__DIR__, 2) . '/uninstall.php'));
        @rmdir($uploads);
        // The importers table is dropped too, for a site uninstalled before the v6 migration ran.
        self::assertSame([
            'DROP TABLE IF EXISTS `wp_fluximporter_templates`',
            'DROP TABLE IF EXISTS `wp_fluximporter_sources`',
            'DROP TABLE IF EXISTS `wp_fluximporter_schedules`',
            'DROP TABLE IF EXISTS `wp_fluximporter_importers`',
            'DROP TABLE IF EXISTS `wp_fluximporter_logs`',
            'DROP TABLE IF EXISTS `wp_fluximporter_jobs`',
            'DROP TABLE IF EXISTS `wp_fluximporter_records`',
            'DROP TABLE IF EXISTS `wp_fluximporter_journal`',
            'DROP TABLE IF EXISTS `wp_fluximporter_notifications`',
            'DROP TABLE IF EXISTS `wp_fluximporter_files`',
            "DELETE FROM wp_options WHERE option_name LIKE 'flux\\\\_importer\\\\_schedule\\\\_lock\\\\_%'",
        ], $GLOBALS['wp_test_calls']['wpdb_query']);
    }
}
