<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationRegistry;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Destination\PrefixedFieldInterface;
use FluxImporter\Destination\TermDestination;
use FluxImporter\Destination\UserDestination;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;

final class DestinationRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        DestinationRegistry::reset();
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_defaults_include_post_user_and_term(): void
    {
        $defaults = DestinationRegistry::getInstance()->getDestinations();

        self::assertSame(PostDestination::class, $defaults['post']);
        self::assertSame(UserDestination::class, $defaults['user']);
        self::assertSame(TermDestination::class, $defaults['term']);
    }

    public function test_filter_can_register_a_new_entity_type(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/destinations'] = static function (array $defaults): array {
            $defaults['stub'] = DestinationStub::class;
            return $defaults;
        };

        $merged = DestinationRegistry::getInstance()->getDestinations();
        self::assertSame(DestinationStub::class, $merged['stub']);
    }

    public function test_has_returns_true_for_known_entity_types(): void
    {
        $registry = DestinationRegistry::getInstance();
        self::assertTrue($registry->has('post'));
        self::assertTrue($registry->has('user'));
        self::assertTrue($registry->has('term'));
        self::assertFalse($registry->has('nope'));
    }

    public function test_describe_returns_sorted_metadata(): void
    {
        $GLOBALS['wp_test_filters']['flux_importer/destinations'] = static function (array $defaults): array {
            $defaults['high'] = HighPriorityStub::class;
            return $defaults;
        };

        $rows = DestinationRegistry::getInstance()->describe();

        // First row should be priority 200, then 100s alphabetically by id.
        self::assertSame('high', $rows[0]['id']);
        self::assertSame(200, $rows[0]['priority']);
        self::assertSame('post', $rows[1]['id']);
        self::assertSame('term', $rows[2]['id']);
        self::assertSame('user', $rows[3]['id']);
    }

    public function test_reset_drops_the_singleton(): void
    {
        $first = DestinationRegistry::getInstance();
        DestinationRegistry::reset();
        $second = DestinationRegistry::getInstance();
        self::assertNotSame($first, $second);
    }

    public function test_field_prefixes_come_from_the_filter(): void
    {
        $woo = new class implements PrefixedFieldInterface {
            public function entityTypes(): array
            {
                return ['post'];
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
            }
        };
        self::assertSame([], DestinationRegistry::getInstance()->prefixes());

        $GLOBALS['wp_test_filters']['flux_importer/field_prefixes'] = static fn (array $p): array => $p + [
            'woo' => $woo,
            'meta' => $woo,
            'acf' => $woo,
            'Bad-Prefix' => $woo,
            'plain' => new \stdClass(),
        ];

        self::assertSame(['woo' => $woo], DestinationRegistry::getInstance()->prefixes());
    }
}

final class HighPriorityStub extends \FluxImporter\Tests\Support\DestinationStub
{
    public function getId(): string
    {
        return 'high';
    }

    public function getLabel(): string
    {
        return 'High';
    }

    public function getEntityType(): string
    {
        return 'high';
    }

    public function getPriority(): int
    {
        return 200;
    }
}
