<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Core;

use FluxImporter\Core\Uuid;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    public function test_v4_returns_36_char_string(): void
    {
        self::assertSame(36, strlen(Uuid::v4()));
    }

    public function test_v4_matches_uuid_v4_shape(): void
    {
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            Uuid::v4()
        );
    }

    public function test_v4_values_are_unique(): void
    {
        $a = Uuid::v4();
        $b = Uuid::v4();
        self::assertNotSame($a, $b);
    }
}
