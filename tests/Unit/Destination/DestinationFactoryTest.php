<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Core\Exceptions\DestinationFactoryException;
use FluxImporter\Destination\DestinationFactory;
use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\TermDestination;
use FluxImporter\Destination\UserDestination;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;

final class DestinationFactoryTest extends TestCase
{
    private DestinationFactory $factory;

    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
        $this->factory = new DestinationFactory(DestinationRegistry::getInstance());
    }

    public function test_create_returns_post_destination_for_post_entity(): void
    {
        self::assertInstanceOf(PostDestination::class, $this->factory->create('post'));
    }

    public function test_create_returns_user_destination_for_user_entity(): void
    {
        self::assertInstanceOf(UserDestination::class, $this->factory->create('user'));
    }

    public function test_create_returns_term_destination_for_term_entity(): void
    {
        self::assertInstanceOf(TermDestination::class, $this->factory->create('term'));
    }

    public function test_create_returns_fresh_instance_per_call(): void
    {
        $first = $this->factory->create('post');
        $second = $this->factory->create('post');
        self::assertNotSame($first, $second);
    }

    public function test_unknown_entity_throws(): void
    {
        $this->expectException(DestinationFactoryException::class);
        $this->expectExceptionMessage('No class registered for entity type "nope"');

        $this->factory->create('nope');
    }

    public function test_class_swap_filter_replaces_built_in(): void
    {
        // Project's add_filter stub only records calls; wire the hook handler directly.
        $GLOBALS['wp_test_filters']['flux_importer/destination_class'] = static function (string $class, string $entityType): string {
            return 'post' === $entityType ? DestinationStub::class : $class;
        };

        self::assertInstanceOf(DestinationStub::class, $this->factory->create('post'));
        self::assertInstanceOf(UserDestination::class, $this->factory->create('user'));
    }

    public function test_filter_returns_non_implementer_throws(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/destination_class'] = static function (): string {
            return \stdClass::class;
        };

        $this->expectException(DestinationFactoryException::class);
        $this->expectExceptionMessageMatches('/does not implement DestinationInterface/');

        $this->factory->create('post');
    }
}
