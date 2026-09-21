<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Importer\ImportResult;
use RuntimeException;

/**
 * A destination whose write raises, standing in for any third-party write that throws.
 *
 * Registered through the `flux_importer/destinations` filter, it is the shortest route to the
 * case ProcessImportEndpoint's failure path exists for: before that path, the throw travelled
 * out of processChunk() to the REST dispatcher and left the log row on `running` for ever.
 */
final class ThrowingDestination implements DestinationInterface
{
    /**
     * Deliberately carries an absolute server path, because that is what a response must never
     * echo back — the same reason the source-read endpoints answer with a fixed message.
     */
    public const MESSAGE = 'Unable to write: /var/www/html/wp-content/uploads/flux-secret-9f3.csv';

    public function getId(): string
    {
        return 'throwing';
    }

    public function getLabel(): string
    {
        return 'Throwing';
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
        throw new RuntimeException(self::MESSAGE);
    }
}
