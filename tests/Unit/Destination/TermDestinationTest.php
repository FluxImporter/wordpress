<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\TermDestination;
use PHPUnit\Framework\TestCase;

/**
 * A destination only describes its target; `RecordWriter` writes the records (WordPress.org review, round 1: the
 * destinations' own writers, which nothing called, are gone).
 */
final class TermDestinationTest extends TestCase
{
    public function test_get_metadata(): void
    {
        $d = new TermDestination();
        self::assertSame('term', $d->getId());
        self::assertSame('Term', $d->getLabel());
        self::assertSame('term', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_it_writes_nothing(): void
    {
        self::assertFalse(method_exists(new TermDestination(), 'upsert'));
    }
}
