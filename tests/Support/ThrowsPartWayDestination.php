<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\PostDestination;
use FluxImporter\Importer\ImportResult;
use RuntimeException;

/**
 * A destination that writes for real, then raises part way through a chunk.
 *
 * `ThrowingDestination` raises on the first record, so nothing has happened when the run
 * dies. This one exists for the harder case: some records genuinely landed in the database
 * before the throw, and what the log row records about them has to stay true. It delegates to
 * the real `PostDestination` so those writes are actual posts, not a tally.
 *
 * `DestinationFactory` instantiates by class-string with no arguments, so how many writes to
 * allow is static state. `arm()` sets and resets it; only a test that calls `arm()` and then
 * registers this class through the `flux_importer/destinations` filter can reach it.
 */
final class ThrowsPartWayDestination implements DestinationInterface
{
    /** Carries an absolute server path, like any real write failure would. */
    public const MESSAGE = 'Destination died part way: /var/www/html/wp-content/uploads/flux-partial-4c1.csv';

    /** Writes to let through before the next upsert() raises. */
    public static int $writesAllowed = 0;

    /** Writes made so far under the current arming. */
    public static int $writes = 0;

    public static function arm(int $writesAllowed): void
    {
        self::$writesAllowed = $writesAllowed;
        self::$writes = 0;
    }

    public function getId(): string
    {
        return 'throws-part-way';
    }

    public function getLabel(): string
    {
        return 'Throws part way';
    }

    public function getEntityType(): string
    {
        return 'post';
    }

    public function getPriority(): int
    {
        return 10;
    }

    public function upsert(DestinationPayload $payload): ImportResult
    {
        if (self::$writes >= self::$writesAllowed) {
            throw new RuntimeException(self::MESSAGE);
        }
        ++self::$writes;

        return (new PostDestination())->upsert($payload);
    }
}
