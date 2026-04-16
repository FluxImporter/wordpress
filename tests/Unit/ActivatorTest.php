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
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function get_charset_collate(): string
            {
                return '';
            }
        };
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
}
