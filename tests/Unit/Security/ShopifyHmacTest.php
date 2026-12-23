<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Security;

use FluxImporter\Tests\Support\ShopifyHmac;
use PHPUnit\Framework\TestCase;

/**
 * The fake protocol's Shopify check agrees with the shared vectors, so the callback replays can trust it.
 */
final class ShopifyHmacTest extends TestCase
{
    public function test_agrees_with_the_shared_vectors(): void
    {
        $vectors = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/shared/oauth/shopify-callback-hmac.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($vectors);
        self::assertNotEmpty($vectors);
        foreach ($vectors as $vector) {
            self::assertSame(
                $vector['valid'],
                ShopifyHmac::verify((string) $vector['rawQuery'], (string) $vector['secret']),
                (string) $vector['name'],
            );
        }
    }
}
