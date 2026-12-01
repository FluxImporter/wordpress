<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Storage\Repositories;

use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\ValueConverters;
use PHPUnit\Framework\TestCase;

/**
 * Template names count UTF-16 units, as EmDash's `name.length` does, so a name valid here is valid in a file.
 */
final class TemplateRepositoryTest extends TestCase
{
    public function test_a_name_is_at_most_100_utf16_units(): void
    {
        self::assertTrue(TemplateRepository::validName(str_repeat("\u{1F600}", 50)));
        self::assertFalse(TemplateRepository::validName(str_repeat("\u{1F600}", 51)));
        self::assertTrue(TemplateRepository::validName(str_repeat('a', 100)));
        self::assertFalse(TemplateRepository::validName(str_repeat('a', 101)));
    }

    public function test_a_fitted_name_keeps_to_100_utf16_units(): void
    {
        $fitted = TemplateRepository::fitName(str_repeat("\u{1F600}", 80), 2);

        self::assertSame(100, ValueConverters::utf16Length($fitted));
        self::assertStringEndsWith(' (2)', $fitted);
        self::assertTrue(TemplateRepository::validName($fitted));
        self::assertSame('Short (3)', TemplateRepository::fitName('Short', 3));
    }
}
