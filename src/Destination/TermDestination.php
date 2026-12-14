<?php

declare(strict_types=1);

namespace FluxImporter\Destination;

/**
 * What the term import target is called, for the destinations list (`DestinationRegistry::describe()`). Writing
 * a record is `RecordWriter`'s.
 */
final class TermDestination implements DestinationInterface
{
    public function getId(): string
    {
        return 'term';
    }

    public function getLabel(): string
    {
        return 'Term';
    }

    public function getEntityType(): string
    {
        return 'term';
    }

    public function getPriority(): int
    {
        return 100;
    }
}
