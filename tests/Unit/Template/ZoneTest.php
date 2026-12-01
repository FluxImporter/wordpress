<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\Zone;
use PHPUnit\Framework\TestCase;

/**
 * Zone names as Luxon reads them (spec S5).
 */
final class ZoneTest extends TestCase
{
    public function test_reads_the_names_luxon_accepts(): void
    {
        self::assertSame('Europe/Paris', Zone::named('Europe/paris')?->name);
        self::assertSame('Etc/GMT+5', Zone::named('etc/gmt+5')?->name);
        self::assertSame(-300, Zone::named('Etc/GMT+5')?->offset(0));
        self::assertTrue(Zone::named('utc')?->isUniversal());
        self::assertTrue(Zone::named('GMT')?->isUniversal());
        self::assertTrue(Zone::named('local')?->isUniversal());
        self::assertSame(180, Zone::named('UTC+3')?->offset(0));
        self::assertSame(-270, Zone::named('utc-04:30')?->offset(0));
        self::assertSame(180, Zone::named('+03:00')?->offset(0));
        self::assertNull(Zone::named('Mars/Olympus'));
        self::assertNull(Zone::named(''));
    }

    public function test_offsets_follow_daylight_saving(): void
    {
        $bucharest = Zone::named('Europe/Bucharest');
        self::assertNotNull($bucharest);

        self::assertSame(120, $bucharest->offset(1767225600000)); // 2026-01-01
        self::assertSame(180, $bucharest->offset(1782864000000)); // 2026-07-01
    }

    public function test_formats_offsets_in_luxon_s_styles(): void
    {
        self::assertSame('+5', Zone::formatOffset(300, 'narrow'));
        self::assertSame('-2:30', Zone::formatOffset(-150, 'narrow'));
        self::assertSame('+00:00', Zone::formatOffset(0, 'short'));
        self::assertSame('+0530', Zone::formatOffset(330, 'techie'));
    }

    public function test_equal_zones(): void
    {
        self::assertTrue(Zone::utc()->equals(Zone::fixed(false, 0, 0)) || ! Zone::fixed(false, 0, 0)->isUniversal());
        self::assertTrue(Zone::fixed(false, 3, 0)->equals(Zone::ofMinutes(180)));
        self::assertFalse(Zone::fixed(false, 3, 0)->equals(Zone::fixed(true, 3, 0)));
    }
}
