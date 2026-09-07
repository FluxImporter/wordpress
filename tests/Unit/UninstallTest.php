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
        // there; uninstalling this plugin must not take it.
        $GLOBALS['wp_test_options']['flux_importer_settings'] = [
            'general' => ['chunk_size' => 10],
            'ai'      => ['provider' => 'openai', 'api_key' => 'sk-x'],
        ];
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;

        require_once dirname(__DIR__, 2) . '/uninstall.php';

        self::assertSame(
            ['ai' => ['provider' => 'openai', 'api_key' => 'sk-x']],
            $GLOBALS['wp_test_options']['flux_importer_settings'],
        );
        self::assertArrayNotHasKey('flux_importer_db_version', $GLOBALS['wp_test_options']);
        self::assertSame([
            'DROP TABLE IF EXISTS `wp_fluximporter_importers`',
            'DROP TABLE IF EXISTS `wp_fluximporter_logs`',
            'DROP TABLE IF EXISTS `wp_fluximporter_files`',
        ], $GLOBALS['wp_test_calls']['wpdb_query']);
    }
}
