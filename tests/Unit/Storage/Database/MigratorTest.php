<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Database;

use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public string $charset_collate = 'utf8mb4_unicode_ci';
            public function get_charset_collate(): string
            {
                return $this->charset_collate;
            }
        };
    }

    public function test_run_creates_three_tables_and_sets_version(): void
    {
        $migrator = new Migrator(currentVersion: 5);
        $migrator->run();

        $calls = $GLOBALS['wp_test_calls']['dbDelta'] ?? [];
        self::assertCount(1, $calls, 'dbDelta should be called once with all queries.');

        $queries = $calls[0]['queries'];
        self::assertIsArray($queries);
        self::assertCount(3, $queries);

        $joined = implode("\n", $queries);
        self::assertStringContainsString('wp_fluximporter_importers', $joined);
        self::assertStringContainsString('wp_fluximporter_logs', $joined);
        self::assertStringContainsString('wp_fluximporter_files', $joined);

        self::assertSame(5, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_run_is_skipped_when_stored_version_is_current(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;

        (new Migrator(currentVersion: 5))->run();

        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls']);
    }

    public function test_run_reapplies_when_stored_version_is_older(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 1;

        (new Migrator(currentVersion: 5))->run();

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(5, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_importers_table_includes_entity_type_column(): void
    {
        (new Migrator(currentVersion: 5))->run();

        $queries = $GLOBALS['wp_test_calls']['dbDelta'][0]['queries'];
        $joined = implode("\n", $queries);
        self::assertStringContainsString(
            "entity_type varchar(20) NOT NULL DEFAULT 'post'",
            $joined,
        );
    }

    public function test_importers_table_includes_description_column(): void
    {
        (new Migrator(currentVersion: 5))->run();

        $queries = $GLOBALS['wp_test_calls']['dbDelta'][0]['queries'];
        $joined = implode("\n", $queries);
        self::assertStringContainsString('description text', $joined);
    }
}
