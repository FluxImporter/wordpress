<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

use FluxImporter\Importer\ImportResult;

interface DestinationInterface
{
    public function getId(): string;

    public function getLabel(): string;

    public function getEntityType(): string;

    public function getPriority(): int;

    public function upsert(DestinationPayload $payload): ImportResult;
}
