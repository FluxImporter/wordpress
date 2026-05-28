<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Destination\DestinationInterface;
use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Importer\ImportResult;

final class DestinationStub implements DestinationInterface
{
    /** @var list<DestinationPayload> */
    public array $upserts = [];

    public ImportResult $next;

    public function __construct(
        private readonly string $id = 'stub',
        private readonly string $label = 'Stub',
        private readonly string $entityType = 'stub',
        private readonly int $priority = 50
    ) {
        $this->next = ImportResult::created(42, []);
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

    public function upsert(DestinationPayload $payload): ImportResult
    {
        $this->upserts[] = $payload;
        return $this->next;
    }
}
