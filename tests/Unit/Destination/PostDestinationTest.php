<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\PostDestination;
use PHPUnit\Framework\TestCase;

/**
 * A destination only describes its target; `RecordWriter` writes the records (WordPress.org review, round 1: the
 * destinations' own writers, which nothing called, are gone).
 */
final class PostDestinationTest extends TestCase
{
    public function test_get_metadata(): void
    {
        $d = new PostDestination();
        self::assertSame('post', $d->getId());
        self::assertSame('Post', $d->getLabel());
        self::assertSame('post', $d->getEntityType());
        self::assertSame(100, $d->getPriority());
    }

    public function test_it_writes_nothing(): void
    {
        self::assertFalse(method_exists(new PostDestination(), 'upsert'));
    }
}
