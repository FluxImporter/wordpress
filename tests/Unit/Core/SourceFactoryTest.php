<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Core\SourceFactory;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;
use PHPUnit\Framework\TestCase;

final class SourceFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_creates_default_api_source(): void
    {
        self::assertInstanceOf(ApiSource::class, (new SourceFactory())->create('api', ['url' => 'x']));
    }

    public function test_creates_default_file_source(): void
    {
        self::assertInstanceOf(FileSource::class, (new SourceFactory())->create('file', []));
    }

    public function test_creates_default_xml_source(): void
    {
        self::assertInstanceOf(XmlSource::class, (new SourceFactory())->create('xml', []));
    }

    public function test_creates_default_csv_source(): void
    {
        self::assertInstanceOf(CsvSource::class, (new SourceFactory())->create('csv', []));
    }

    public function test_emits_source_class_filter(): void
    {
        $received = [];
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] = static function (
            string $class,
            string $type,
            array $config
        ) use (&$received): string {
            $received[] = ['class' => $class, 'type' => $type, 'config' => $config];
            return $class;
        };

        (new SourceFactory())->create('api', ['url' => 'x']);

        self::assertCount(1, $received);
        self::assertSame('api', $received[0]['type']);
        self::assertSame(ApiSource::class, $received[0]['class']);
    }

    public function test_filter_can_substitute_class(): void
    {
        $custom = new class ([]) implements SourceInterface {
            /** @param array<string, mixed> $config */
            public function __construct(array $config)
            {
            }
            public function fetch(): array
            {
                return [['custom' => true]];
            }
            public function validate(): bool
            {
                return true;
            }
            public function getMetadata(): array
            {
                return [];
            }
        };

        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => get_class($custom);

        $source = (new SourceFactory())->create('api', []);
        self::assertNotInstanceOf(ApiSource::class, $source);
    }

    public function test_throws_on_unknown_type_without_filter_override(): void
    {
        $this->expectException(SourceFactoryException::class);
        (new SourceFactory())->create('unknown', []);
    }

    public function test_throws_when_resolved_class_does_not_implement_interface(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/source_class'] =
            static fn (string $class, string $type, array $config): string => \stdClass::class;

        $this->expectException(SourceFactoryException::class);
        (new SourceFactory())->create('api', []);
    }
}
