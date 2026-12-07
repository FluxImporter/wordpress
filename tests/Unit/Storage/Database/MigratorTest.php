<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Database;

use FluxImporter\Storage\Database\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * The schema half of the migrator. Turning importers into templates needs a real database: see
 * tests/WordPress/MigrationTest.php.
 */
final class MigratorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_options'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $GLOBALS['wpdb'] = new \wpdb();
    }

    public function test_run_creates_six_tables_drops_the_logs_and_sets_version(): void
    {
        (new Migrator(currentVersion: 10))->run();

        $calls = $GLOBALS['wp_test_calls']['dbDelta'] ?? [];
        self::assertCount(1, $calls, 'dbDelta should be called once with all queries.');

        $queries = $calls[0]['queries'];
        self::assertIsArray($queries);
        self::assertCount(8, $queries);

        $joined = implode("\n", $queries);
        self::assertStringContainsString('wp_fluximporter_schedules', $joined);
        self::assertStringContainsString('wp_fluximporter_sources', $joined);
        self::assertStringContainsString('wp_fluximporter_templates', $joined);
        self::assertStringContainsString('wp_fluximporter_jobs', $joined);
        self::assertStringContainsString('wp_fluximporter_records', $joined);
        self::assertStringContainsString('wp_fluximporter_journal', $joined);
        self::assertStringContainsString('wp_fluximporter_files', $joined);
        self::assertStringContainsString('wp_fluximporter_notifications', $joined);
        self::assertStringNotContainsString('wp_fluximporter_logs', $joined);
        self::assertContains(
            'DROP TABLE IF EXISTS wp_fluximporter_logs',
            $GLOBALS['wp_test_calls']['wpdb_query'] ?? [],
            'slice 1\'s job log goes with its engine',
        );

        self::assertSame(10, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_the_importers_table_is_no_longer_created(): void
    {
        (new Migrator(currentVersion: 6))->run();

        $joined = implode("\n", $GLOBALS['wp_test_calls']['dbDelta'][0]['queries']);
        self::assertStringNotContainsString('wp_fluximporter_importers', $joined);
    }

    public function test_run_is_skipped_when_stored_version_is_current(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 6;

        (new Migrator(currentVersion: 6))->run();

        self::assertArrayNotHasKey('dbDelta', $GLOBALS['wp_test_calls']);
    }

    public function test_run_reapplies_when_stored_version_is_older(): void
    {
        $GLOBALS['wp_test_options']['flux_importer_db_version'] = 5;

        (new Migrator(currentVersion: 6))->run();

        self::assertArrayHasKey('dbDelta', $GLOBALS['wp_test_calls']);
        self::assertSame(6, $GLOBALS['wp_test_options']['flux_importer_db_version']);
    }

    public function test_templates_table_keeps_the_revision_and_the_migration_notes(): void
    {
        (new Migrator(currentVersion: 6))->run();

        $joined = implode("\n", $GLOBALS['wp_test_calls']['dbDelta'][0]['queries']);
        self::assertStringContainsString('revision int NOT NULL DEFAULT 1', $joined);
        self::assertStringContainsString('migration_notes longtext', $joined);
        self::assertStringContainsString('template longtext NOT NULL', $joined);
    }

    public function test_without_an_importers_table_only_the_job_log_is_dropped(): void
    {
        (new Migrator(currentVersion: 6))->run();

        $drops = array_values(array_filter(
            $GLOBALS['wp_test_calls']['wpdb_query'] ?? [],
            static fn (string $q): bool => str_contains($q, 'DROP'),
        ));
        self::assertSame(['DROP TABLE IF EXISTS wp_fluximporter_logs'], $drops);
    }
}
