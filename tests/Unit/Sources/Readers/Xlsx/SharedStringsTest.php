<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\SharedStrings;
use PHPUnit\Framework\TestCase;

final class SharedStringsTest extends TestCase
{
    public function test_gives_each_string_back_by_index(): void
    {
        $strings = new SharedStrings();
        foreach (['a', '', 'é😀', 'last'] as $s) {
            $strings->add($s);
        }

        self::assertSame(4, $strings->count());
        self::assertSame(['a', '', 'é😀', 'last'], array_map([$strings, 'get'], [0, 1, 2, 3]));
        self::assertNull($strings->get(4));
        self::assertNull($strings->get(-1));
    }
}
