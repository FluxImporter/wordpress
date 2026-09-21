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
            identityValues: ['sku' => 'ABC'],
        );

        self::assertSame('sku=ABC', $payload->compositeIdentity);
        self::assertSame('imp-1', $payload->importerId);
        self::assertSame('Hello', $payload->title);
        self::assertSame('World', $payload->content);
        self::assertSame(['post_status' => 'draft'], $payload->coreFields);
        self::assertSame(['sku' => 'ABC'], $payload->meta);
        self::assertSame(['category' => [1, 2]], $payload->taxAssignments);
        self::assertSame('post', $payload->entityHint);
        self::assertSame(['sku' => 'ABC'], $payload->identityValues);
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
            identityValues: [],
        );

        self::assertSame('', $payload->compositeIdentity);
        self::assertSame('', $payload->importerId);
        self::assertSame('', $payload->title);
        self::assertSame('', $payload->content);
        self::assertSame('', $payload->entityHint);
        self::assertSame([], $payload->coreFields);
        self::assertSame([], $payload->meta);
        self::assertSame([], $payload->taxAssignments);
        self::assertSame([], $payload->identityValues);
    }

    public function test_core_fields_for_create_drops_the_entity_id_and_keeps_everything_else(): void
    {
        // The one key that is a write target rather than a field. Every destination builds
        // its create arguments from this, including a third-party one -- see the method's
        // own docblock for why the rule lives here rather than inside each destination.
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=ABC',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: ['ID' => 7, 'post_status' => 'draft', 'post_author' => 3],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'ABC'],
        );

        self::assertSame(['post_status' => 'draft', 'post_author' => 3], $payload->coreFieldsForCreate());
        // The property itself is untouched: the update branches still read it, and readonly
        // means there is nothing to mutate anyway.
        self::assertSame(['ID' => 7, 'post_status' => 'draft', 'post_author' => 3], $payload->coreFields);
    }

    public function test_core_fields_for_create_leaves_a_lowercase_id_alone(): void
    {
        // WordPress checks `$postarr['ID']` and `$userdata['ID']` exactly, so 'id' is an
        // ordinary field name and dropping it would be silently discarding someone's data.
        $payload = new DestinationPayload(
            compositeIdentity: 'sku=ABC',
            importerId: 'imp-1',
            title: 'Hello',
            content: '',
            coreFields: ['id' => 7],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: ['sku' => 'ABC'],
        );

        self::assertSame(['id' => 7], $payload->coreFieldsForCreate());
    }
}
