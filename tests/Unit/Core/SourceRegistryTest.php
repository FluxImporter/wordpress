<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\SourceRegistry;
use PHPUnit\Framework\TestCase;

final class SourceRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];

        $ref = new \ReflectionProperty(SourceRegistry::class, 'instance');
        $ref->setValue(null, null);
    }

    public function test_get_instance_returns_singleton(): void
    {
        self::assertSame(SourceRegistry::getInstance(), SourceRegistry::getInstance());
    }

    public function test_default_sources_are_present(): void
    {
        $sources = SourceRegistry::getInstance()->getSources();

        self::assertArrayHasKey('api', $sources);
        self::assertArrayHasKey('file', $sources);
        self::assertSame('ApiSourceConfig', $sources['api']['component']);
        self::assertSame('FileSourceConfig', $sources['file']['component']);
    }

    public function test_xml_and_csv_are_not_source_types(): void
    {
        $sources = SourceRegistry::getInstance()->getSources();

        self::assertArrayNotHasKey('xml', $sources);
        self::assertArrayNotHasKey('csv', $sources);
        self::assertFalse(SourceRegistry::getInstance()->has('xml'));
        self::assertFalse(SourceRegistry::getInstance()->has('csv'));
    }

    public function test_every_default_names_a_component_that_exists_in_the_wizard(): void
    {
        $shipped = ['ApiSourceConfig', 'FileSourceConfig'];

        foreach (SourceRegistry::getInstance()->getSources() as $type => $entry) {
            self::assertContains(
                (string) $entry['component'],
                $shipped,
                "Source type \"{$type}\" names a config component the wizard does not ship",
            );
        }
    }

    public function test_filter_can_add_source(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer_import_sources'] = static function (array $sources): array {
            $sources['database'] = [
                'type'        => 'database',
                'label'       => 'Database',
                'icon'        => 'database',
                'description' => 'Imports from databases',
                'component'   => 'DatabaseSourceConfig',
                'group'       => 'Custom Sources',
            ];
            return $sources;
        };

        $sources = SourceRegistry::getInstance()->getSources();
        self::assertArrayHasKey('database', $sources);
        self::assertSame('DatabaseSourceConfig', $sources['database']['component']);
    }

    public function test_each_default_entry_has_required_keys(): void
    {
        foreach (SourceRegistry::getInstance()->getSources() as $type => $entry) {
            foreach (['type', 'label', 'icon', 'description', 'component', 'group'] as $key) {
                self::assertArrayHasKey($key, $entry, "Missing {$key} for {$type}");
            }
        }
    }

    public function test_has_returns_true_for_registered_type(): void
    {
        self::assertTrue(SourceRegistry::getInstance()->has('api'));
    }

    public function test_has_returns_false_for_unknown_type(): void
    {
        self::assertFalse(SourceRegistry::getInstance()->has('nope'));
    }

    public function test_reset_clears_singleton(): void
    {
        $first = SourceRegistry::getInstance();
        SourceRegistry::reset();
        self::assertNotSame($first, SourceRegistry::getInstance());
    }
}
