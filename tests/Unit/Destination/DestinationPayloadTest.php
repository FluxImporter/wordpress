<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use PHPUnit\Framework\TestCase;

final class DestinationPayloadTest extends TestCase
{
    public function test_construction_exposes_all_fields(): void
    {
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=ABC',
            importerId: 'imp-1',
            title: 'Hello',
            content: 'World',
            coreFields: ['post_status' => 'draft'],
            meta: ['sku' => 'ABC'],
            taxAssignments: ['category' => [1, 2]],
            entityHint: 'post',
        );

        self::assertSame('sku=ABC', $payload->compositeIdentity);
        self::assertSame('imp-1', $payload->importerId);
        self::assertSame('Hello', $payload->title);
        self::assertSame('World', $payload->content);
        self::assertSame(['post_status' => 'draft'], $payload->coreFields);
        self::assertSame(['sku' => 'ABC'], $payload->meta);
        self::assertSame(['category' => [1, 2]], $payload->taxAssignments);
        self::assertSame('post', $payload->entityHint);
    }

    public function test_supports_empty_collections(): void
    {
        $payload = new DestinationPayload(
            compositeIdentity: '',
            importerId: '',
            title: '',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: '',
        );

        self::assertSame('', $payload->compositeIdentity);
        self::assertSame('', $payload->importerId);
        self::assertSame('', $payload->title);
        self::assertSame('', $payload->content);
        self::assertSame('', $payload->entityHint);
        self::assertSame([], $payload->coreFields);
        self::assertSame([], $payload->meta);
        self::assertSame([], $payload->taxAssignments);
    }
}
