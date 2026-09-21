<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Importer\ImportResult;
use FluxImporter\Tests\Support\DestinationStub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DestinationInterfaceTest extends TestCase
{
    public function test_interface_declares_the_five_methods(): void
    {
        $reflection = new ReflectionClass(DestinationInterface::class);
        $methods = array_map(static fn ($m) => $m->getName(), $reflection->getMethods());
        self::assertSame(
            ['getId', 'getLabel', 'getEntityType', 'getPriority', 'upsert'],
            $methods,
        );
    }

    public function test_stub_implements_interface_and_returns_import_result(): void
    {
        $stub = new DestinationStub();
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=1',
            importerId: 'imp',
            title: 'T',
            content: 'C',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'h',
            identityValues: ['sku' => '1'],
        );
        self::assertInstanceOf(ImportResult::class, $stub->upsert($payload));
        self::assertCount(1, $stub->upserts);
        self::assertSame($payload, $stub->upserts[0]);
    }
}
