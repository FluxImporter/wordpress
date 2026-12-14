<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Destination\DestinationInterface;

class DestinationStub implements DestinationInterface
{
    public function __construct(
        private readonly string $id = 'stub',
        private readonly string $label = 'Stub',
        private readonly string $entityType = 'stub',
        private readonly int $priority = 50
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }
}
