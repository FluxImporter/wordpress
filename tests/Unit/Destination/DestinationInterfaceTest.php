<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DestinationInterfaceTest extends TestCase
{
    public function test_interface_declares_the_four_describing_methods(): void
    {
        $reflection = new ReflectionClass(DestinationInterface::class);
        $methods = array_map(static fn ($m) => $m->getName(), $reflection->getMethods());
        self::assertSame(['getId', 'getLabel', 'getEntityType', 'getPriority'], $methods);
    }

    public function test_stub_implements_interface(): void
    {
        $stub = new DestinationStub();
        self::assertInstanceOf(DestinationInterface::class, $stub);
        self::assertSame('stub', $stub->getId());
    }
}
