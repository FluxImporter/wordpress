<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\CsvRecordDetector;
use PHPUnit\Framework\TestCase;

final class CsvRecordDetectorTest extends TestCase
{
    public function test_detect_always_returns_empty(): void
    {
        self::assertSame([], (new CsvRecordDetector())->detect([]));
        self::assertSame([], (new CsvRecordDetector())->detect(['path' => '/anything.csv']));
    }
}
