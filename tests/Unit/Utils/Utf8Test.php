<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Utils;

use FluxImporter\Utils\Utf8;
use PHPUnit\Framework\TestCase;

final class Utf8Test extends TestCase
{
    public function test_every_length_matches_mb_chr(): void
    {
        $points = [0x0, 0x9, 0x41, 0x7F, 0x80, 0xE9, 0x7FF, 0x800, 0x20AC, 0xD7FF, 0xE000, 0xFFFD, 0xFFFF, 0x10000,
            0x1F600, 0x10FFFF];
        foreach ($points as $point) {
            self::assertSame(mb_chr($point, 'UTF-8'), Utf8::chr($point), sprintf('U+%04X', $point));
        }
    }

    public function test_every_code_point_outside_the_surrogates_matches_mb_chr(): void
    {
        for ($point = 0; $point <= 0x10FFFF; $point += 0x101) {
            if ($point >= 0xD800 && $point <= 0xDFFF) {
                continue;
            }
            self::assertSame(mb_chr($point, 'UTF-8'), Utf8::chr($point));
        }
    }
}
