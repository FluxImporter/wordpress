<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * An import target as the destinations list shows it (`flux_importer/destinations`). Records are written by
 * `RecordWriter`, never by a destination.
 */
interface DestinationInterface
{
    public function getId(): string;

    public function getLabel(): string;

    public function getEntityType(): string;

    public function getPriority(): int;
}
